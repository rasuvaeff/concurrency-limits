# rasuvaeff/concurrency-limits

[![Latest Stable Version](https://poser.pugx.org/rasuvaeff/concurrency-limits/v)](https://packagist.org/packages/rasuvaeff/concurrency-limits)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/concurrency-limits/downloads)](https://packagist.org/packages/rasuvaeff/concurrency-limits)
[![Build](https://github.com/rasuvaeff/concurrency-limits/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/concurrency-limits/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/concurrency-limits/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/concurrency-limits/actions/workflows/static-analysis.yml)
[![Psalm level](https://img.shields.io/badge/psalm-level_1-blue.svg)](https://github.com/rasuvaeff/concurrency-limits/actions/workflows/static-analysis.yml)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/concurrency-limits/php)](https://packagist.org/packages/rasuvaeff/concurrency-limits)
[![License](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE.md)
[Русская версия](README.ru.md)

Adaptive concurrency limiter for PHP: a drop-in bulkhead whose limit follows
latency and overload instead of being fixed. A port of the AIMD algorithm from
Netflix [concurrency-limits](https://github.com/Netflix/concurrency-limits).

> Using an AI coding assistant? [llms.txt](llms.txt) contains a compact API reference you can share with the model.

> **Status: 0.x, in development.** AIMD, Vegas, Gradient2, in-memory, APCu
> and Redis stores and a PSR-15 load-shedding middleware are in. The API may
> change in minor releases until 1.0.

## Requirements

- PHP 8.3+
- [`rasuvaeff/bulkhead`](https://github.com/rasuvaeff/bulkhead) ^1.5 — the `Bulkhead` interface and `BulkheadFullException`
- [`rasuvaeff/context`](https://github.com/rasuvaeff/context) ^1.0 — the budget that caps waiting
- optional: `ext-apcu` (`ApcuAdaptiveStore`), `ext-redis` or `predis/predis` (`RedisAdaptiveStore`), `psr/http-server-middleware` + a PSR-17 factory (`LoadSheddingMiddleware`)
- [`rasuvaeff/duration`](https://github.com/rasuvaeff/duration) ^1.1

## Installation

```bash
composer require rasuvaeff/concurrency-limits
```

## Usage

```php
use Rasuvaeff\ConcurrencyLimits\AdaptiveBulkhead;
use Rasuvaeff\ConcurrencyLimits\AimdLimit;
use Rasuvaeff\ConcurrencyLimits\ApcuAdaptiveStore;
use Rasuvaeff\Duration\Duration;

// PHP-FPM: one limit per host, shared by every worker through APCu.
$bulkhead = new AdaptiveBulkhead(
    name: 'payments-api',
    algorithm: new AimdLimit(timeout: Duration::millis(300)),
    store: new ApcuAdaptiveStore(),
    lease: Duration::seconds(30),
    isDrop: static fn(\Throwable $e): bool => $e instanceof TimeoutException,
);

$result = $bulkhead->call(static fn() => $client->charge($order));
```

Every call takes a slot under the current limit and releases it with a sample.
Without a free slot it is rejected at once, or [waits](#waiting-for-a-slot). The caller whose sample closes a window applies the
algorithm and publishes the new limit:

| Window outcome | AIMD |
|---|---|
| any call dropped, or average round trip above `timeout` | `limit = floor(limit × backoffRatio)` |
| healthy, and at least half the limit was in use | `limit + 1` |
| healthy, less than half in use | unchanged — an idle limiter does not drift up |

The result is always clamped to `[minLimit, maxLimit]`.

### What counts as a sample

| Call | Sample |
|---|---|
| returns | `dropped = false` |
| throws, `isDrop` returns true (timeouts, 503 downstream) | `dropped = true` |
| throws anything else (validation, 404) | none — it says nothing about load |
| outlives its `lease` (returned or not) | `dropped = true`, real round trip — its slot was already reclaimed |
| rejected with `BulkheadFullException` | none |

### Priorities

`withShare()` returns the same bulkhead — same name, limit and slots — for
calls that may fill only a part of the limit. Under overload they are the first
to be rejected:

```php
$batch = $bulkhead->withShare(percent: 60);

$bulkhead->call($charge);  // admitted while live slots < limit
$batch->call($syncReport); // admitted while live slots < 60% of the limit
```

The share is rounded down to at least one slot and counts **all** live slots of
the name, not only those of its own priority. A later `withShare()` replaces the
earlier one. `limit()` stays the whole limit; `availableSlots()` and
`BulkheadFullException::$maxConcurrent` reflect the share.

- **It is a ceiling, not a reservation.** Important calls may take every slot,
  and then background calls do not get in at all. (Netflix partitions work the
  other way round: they guarantee a minimum and exceed the total limit for it.)
- **A small limit is a coarse one.** With a limit of 1 all shares are equal.
- **A share of 50 or less cannot raise the limit on its own.** The algorithms
  raise it only while at least half of it is in use: at a limit of 21 a 50%
  share stops at 10 slots, and 11 are needed. Until more important calls arrive,
  the limit does not grow.
- **Background load alone inflates the limit.** AIMD raises it until the calls
  themselves reach about twice the capacity C, so with a share `s` it settles
  near `2C / s`: about 3.3C at 60% instead of 2C (simulated). Important calls
  arriving then are admitted up to that limit until AIMD backs off. Set
  `maxLimit` to what the downstream survives.

### Waiting for a slot

```php
use Rasuvaeff\ConcurrencyLimits\WaitPolicy;

$bulkhead = new AdaptiveBulkhead(
    name: 'payments-api',
    algorithm: new AimdLimit(timeout: Duration::millis(300)),
    store: new ApcuAdaptiveStore(),
    lease: Duration::seconds(30),
    wait: new WaitPolicy(maxWait: Duration::millis(200)),
);
```

A call without a slot tries again every `pollInterval` ± jitter and is rejected
with `BulkheadFullException` (`$waited` tells how long it took) after `maxWait`.

- **No queue and no order.** A freed slot goes to whoever asks first, and is
  noticed up to one `pollInterval` late. Every attempt is one more store round
  trip.
- **A waiting call occupies its PHP worker.** Under PHP-FPM keep `maxWait`
  short, or the queue only moves from the downstream into your worker pool.
- **Waiting is not part of the round trip**, so it does not lower the limit.
- **`InMemoryAdaptiveStore` needs concurrency inside the process** (fibers,
  Swoole coroutines with a matching `sleeper`). In a plain synchronous process
  nobody can free a slot while the only thread sleeps.
- `withContext()` (called by a `rasuvaeff/resilience` pipeline with `context:`)
  caps the wait by the remaining budget. An expired or cancelled context takes
  no slot and throws `ContextExpiredException` or `ContextCancelledException`,
  never `BulkheadFullException`.
- `onAccepted` and `onRejected` receive the name, the time waited and the share:
  enough to see whether waiting helps and which priority is being shed.

### Choosing a store

| Store | Limit per | Round trips per call | Window time | Use for |
|---|---|---|---|---|
| `InMemoryAdaptiveStore` | process | none | `hrtime()` | RoadRunner, Swoole, CLI workers, tests — under PHP-FPM every request starts over |
| `ApcuAdaptiveStore` | host | none (`apcu_add` spinlock) | `hrtime()` | PHP-FPM; a limit per node, as Netflix runs it |
| `RedisAdaptiveStore` | cluster | 2 (acquire, release) + 1 per closed window | Redis `TIME` | one shared limit for all hosts |

All three keep slots, the open window and the estimate of a name together, so
one atomic step admits a call and another releases it with its sample. A
window is claimed by exactly one caller; its new estimate is published with a
version check and re-applied up to three times if another caller won the race.
Fail-closed: a busy APCu lock rejects the call; an unreachable Redis throws.
Redis keys are hash-tagged (`{name}`) for Redis Cluster.

```php
use Rasuvaeff\ConcurrencyLimits\Redis\PhpRedisScriptRunner;
use Rasuvaeff\ConcurrencyLimits\RedisAdaptiveStore;

$store = new RedisAdaptiveStore(new PhpRedisScriptRunner($redis)); // or PredisScriptRunner
```

### Choosing an algorithm

| Algorithm | Reacts to | Settles at (simulated server, capacity C, timeout 2× base latency) | Use when |
|---|---|---|---|
| `AimdLimit` (default) | drops and `rtt > timeout` | ≈ 2C: grows until calls hit the timeout | you have a latency budget; simplest to reason about |
| `VegasLimit` | estimated queue `limit × (1 − baseline / rtt)` | ≈ C … C + 26 | latency grows with load before anything fails |
| `Gradient2Limit` | short vs long-term average round trip | follows changes in latency, not capacity | latency drifts; it does not converge to C under steady queueing |

The ranges come from `tests/SimulatedServerTest.php` (servers with capacity
2–300 and base latency 0.5–50 ms, demand 10×C). AIMD and Vegas shed to the
new capacity when it halves and recover when it returns. Gradient2 does not
track capacity: it shrinks when latency jumps and grows back when latency
returns. Under stable latency its gradient is 1, so it adds `queueSize` every
window until `inflight < limit / 2` — about twice the demand, capped by
`maxLimit`, whatever the capacity (Netflix behaves the same).

### Configuration

| Class | Parameter | Default | Notes |
|---|---|---|---|
| `AimdLimit` | `timeout` | required | latency budget; Netflix uses 5 s, which a PHP handler rarely reaches, so the limit would sit at `maxLimit` |
| | `initialLimit` | 20 | as Netflix |
| | `minLimit` | 1 | Netflix: 20; 1 lets the limit shed below its start |
| | `maxLimit` | 200 | as Netflix |
| | `backoffRatio` | 0.9 | `[0.5, 1)`, as Netflix |
| `VegasLimit` | `initialLimit` / `minLimit` / `maxLimit` | 20 / 1 / 1000 | as Netflix, except `minLimit` |
| | `smoothing` | 1.0 | `(0, 1]`; 1 = no smoothing |
| | `probeMultiplier` | 30 | the baseline round trip is re-measured every `jitter × probeMultiplier × limit` windows |
| | `jitter` | `Randomizer::getFloat(0.5, 1.0)` | inject a fixed value in tests |
| `Gradient2Limit` | `initialLimit` / `minLimit` / `maxLimit` | 20 / 1 / 200 | as Netflix, except `minLimit` |
| | `smoothing` | 0.2 | `(0, 1]` |
| | `queueSize` | 4 | headroom added on top of the gradient |
| | `longWindow` | 600 | windows in the long-term average (first 10 are a plain average) |
| | `rttTolerance` | 1.5 | ≥ 1; how much slower than the long average still counts as healthy |
| `WindowPolicy` | `size` | 10 | the window closes after `size` samples **and** `minDuration` |
| | `minDuration` | 1 s | |
| `AdaptiveBulkhead` | `name` | required | `/^[A-Za-z0-9_.:-]+\z/` — becomes a store key |
| | `lease` | required | TTL of a held slot |
| | `isDrop` | none | which exceptions signal overload |
| | `clock` | `hrtime()` | monotonic microseconds for round trips and waiting; inject one in tests |
| | `observer` | none | `LimitObserver::limitChanged(name, previous, current)` on every change of the enforced limit |
| | `wait` | none | `WaitPolicy`; none = reject at once |
| | `sleeper` | `usleep()` | `Rasuvaeff\Bulkhead\Sleeper\SleeperInterface`; `FakeSleeper` in tests |
| | `onAccepted` / `onRejected` | none | `Closure(string $name, Duration $waited, int $sharePercent)` |
| `WaitPolicy` | `maxWait` | required | > 0 |
| | `pollInterval` | 50 ms | > 0 |
| | `pollJitter` | 0.5 | `[0, 1]`; each pause varies within ±(jitter × interval) |
| `InMemoryAdaptiveStore` | `clock` | `hrtime()` | window time and leases; pass the bulkhead's fake clock in tests |
| `ApcuAdaptiveStore` | `keyPrefix` | `concurrency-limits:` | |
| | `lockMaxAttempts` / `lockRetryMicros` | 100 / 1000 | ~100 ms spin budget, as `ApcuBulkheadStore` |
| | `stateTtl` | 1 day | ≥ 1 s; an idle name forgets its limit after it; an entry with running calls lives at least until their leases end |
| `RedisAdaptiveStore` | `keyPrefix` | `concurrency-limits:` | |
| | `stateTtl` | 1 day | ≥ 1 ms |
| `LoadSheddingMiddleware` | `retryAfterSeconds` | 1 | ≥ 0 |

### With rasuvaeff/resilience

`AdaptiveBulkhead` implements `Rasuvaeff\Bulkhead\Bulkhead` and throws
`BulkheadFullException`, so it plugs into a pipeline unchanged:

```php
$pipeline = Pipeline::for('payments-api')->bulkhead($bulkhead)->build();
```

### PSR-15 load shedding

```php
use Rasuvaeff\ConcurrencyLimits\LoadSheddingMiddleware;

$middleware = new LoadSheddingMiddleware($bulkhead, $responseFactory, retryAfterSeconds: 2);
```

A closure picks the bulkhead per request:

```php
$middleware = new LoadSheddingMiddleware(
    static fn(ServerRequestInterface $request): Bulkhead => str_starts_with($request->getUri()->getPath(), '/export') ? $batch : $bulkhead,
    $responseFactory,
);
```

Full → `503 Service Unavailable` with `Retry-After`. Like Netflix's servlet
filter it looks at exceptions only: a handler that returns a 5xx response is a
successful call; exceptions propagate and the bulkhead's `isDrop` decides
whether they signal overload. Any `Bulkhead` works, not only the adaptive one.

### Public API

| Class | Description |
|---|---|
| `AdaptiveBulkhead` | `call()`, `withShare()`, `withContext()`, `availableSlots()`, `limit()`, `name()` |
| `WaitPolicy` | how long and how often a call retries for a slot; `pause()` |
| `LimitAlgorithm` | interface: `initial(): LimitEstimate`, `update(LimitEstimate, Sample): LimitEstimate` |
| `LimitEstimate` | fractional limit plus the algorithm's own state (Vegas baseline, Gradient2 average); `limit()` is the enforced integer |
| `AimdLimit` | additive increase, multiplicative decrease |
| `VegasLimit` | queue estimate against the lowest observed round trip |
| `Gradient2Limit` | gradient of short vs long-term round trip |
| `Sample` | round trip (µs), inflight at start, dropped |
| `SampleWindow` | samples collected towards the next update; `aggregate()` = average round trip, peak inflight, any drop |
| `WindowPolicy` | when a window closes |
| `AdaptiveStore` | interface: `acquire()`, `release()` (claims a closed window), `publish()` (version check), `limit()`, `activeCount()` |
| `InMemoryAdaptiveStore` | per-process store |
| `ApcuAdaptiveStore` | per-host store; `isAvailable()` |
| `RedisAdaptiveStore` | cluster-wide store over a `Redis\RedisScriptRunner` |
| `Redis\PhpRedisScriptRunner`, `Redis\PredisScriptRunner` | Lua runners for ext-redis and predis |
| `AdmissionRequest` | what `acquire()` is asked for: `initialLimit`, `lease`, `sharePercent`; `allowed(limit)` = slots this share may fill |
| `Admission` | `token` (null = rejected), enforced `limit`, `inflight` including the call, `allowed` for its share |
| `ClosedWindow` | aggregate sample + the `EstimateSnapshot` to apply it to |
| `EstimateSnapshot` | stored estimate (null until first publish) + version |
| `LimitObserver` | interface: `limitChanged(name, previous, current)` |
| `LoadSheddingMiddleware` | PSR-15: 503 + `Retry-After` when full; takes a `Bulkhead` or a closure choosing one per request |

## Security

- **The limit only learns from admitted calls.** Rejected calls record
  nothing, so if `minLimit` is at or below the number of slots held by
  long-running calls, every new call is rejected and the limit cannot recover
  until those slots are released or their leases expire. Keep `minLimit`
  above the slots you expect to stay held.
- **`InMemoryAdaptiveStore` does not adapt under PHP-FPM**: every request
  starts with an empty store. Under FPM use `ApcuAdaptiveStore` (per host) or
  `RedisAdaptiveStore` (per cluster).
- **Stores fail closed.** A busy APCu lock rejects the call (and a release under
  a busy lock drops its sample; the slot expires with its lease). Redis errors
  propagate from `call()`. They can come after the callback has run, when the
  slot is freed or the limit is published: a wrapper that fails open by calling
  again would run the callback twice. When the callback threw, its exception
  goes out and the store's one is in `getPrevious()`.
- **Slots and the limit live only in the store.** If Redis restarts without
  persistence, fails over before replication, or evicts the keys, the calls
  already running are forgotten, and new ones are admitted on top of them from
  the initial limit. The same happens in APCu when PHP-FPM restarts or the cache
  is cleared.
- **Redis window time is Redis `TIME`** (wall clock): a clock step on the Redis
  host can close a window early or late. Round trips are always measured in
  PHP with `hrtime()`.
- **A priority taken from the client is not a priority.** Pick the share from
  something the server knows (route, authenticated client), not from a header
  anyone can send.
- `name` is validated before it reaches a Redis/APCu key.

## Examples

See [examples/](examples/) for runnable scripts.
Examples are expected to execute without fatal errors and stay aligned with the
documented public API.

| Script | Shows | Needs server? |
|---|---|---|
| `basic.php` | AIMD under a simulated clock: grows while healthy, shrinks when latency passes the timeout, grows back | no |
| `overload.php` | AIMD, Vegas and Gradient2 side by side through a capacity drop and recovery of a simulated downstream | no |
| `middleware.php` | `LoadSheddingMiddleware`: 200 with a free slot, 503 + `Retry-After` when full | no |
| `priorities.php` | `withShare()` and `WaitPolicy`: batch calls are shed first, a waiting call gets a freed slot | no |
| `apcu.php` | Two bulkheads sharing slots and the limit through APCu, as two FPM workers would | no (needs `ext-apcu`) |
| `redis.php` | Cluster-wide limit in Redis via predis; `LimitObserver` prints each change | yes |

## Development

No PHP/Composer on the host — run in Docker via the `composer:2` image:

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer install
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
docker run --rm -v "$PWD":/app -w /app composer:2 composer release-check
```

Or with Make:

```bash
make install
make build
make cs-fix
make test
make test-coverage
make integration
make mutation
make release-check
```

`make test-coverage` and `make mutation` bootstrap `pcov` inside the
`composer:2` container because the base image has no coverage driver.

`make integration` runs `tests/Integration` against a throwaway Redis and
ext-apcu/redis/pcntl. The suite fails, rather than skips, without them.
`make mutation` needs the same: Infection runs the `Mutation` suite (Unit +
Integration), because the APCu store and the Redis runners are only exercised
against the real backends.

## License

[BSD-3-Clause](LICENSE.md)
