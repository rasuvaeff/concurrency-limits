---
name: rasuvaeff-concurrency-limits
description: >-
  Protect a downstream with an adaptive concurrency limit using
  rasuvaeff/concurrency-limits — AdaptiveBulkhead whose limit follows latency
  and drops (AimdLimit, VegasLimit, Gradient2Limit; ports of Netflix
  concurrency-limits), shared per process (InMemoryAdaptiveStore), per host
  (ApcuAdaptiveStore) or per cluster (RedisAdaptiveStore), plus a PSR-15
  LoadSheddingMiddleware. Use when writing, reviewing or debugging adaptive
  limiting, request priorities, load shedding or BulkheadFullException handling in a project that
  has this package installed.
---

# rasuvaeff/concurrency-limits

`AdaptiveBulkhead` implements `Rasuvaeff\Bulkhead\Bulkhead`: admission (at once,
or after a short wait) under a limit that a `LimitAlgorithm` moves after every closed window
of samples. Namespace `Rasuvaeff\ConcurrencyLimits`. Status 0.x.

## Safety rules — verify these on every change

1. **Pick the store that matches the deployment.** `InMemoryAdaptiveStore`
   does NOT adapt under PHP-FPM (empty on every request) — tests, CLI,
   RoadRunner/Swoole only. FPM: `ApcuAdaptiveStore` (limit per host) or
   `RedisAdaptiveStore` (one limit for the cluster, 2 Redis round trips per call).

2. **`isDrop` decides what overload means.** Only exceptions it accepts
   (timeouts, 503 from downstream) lower the limit; any other exception records
   no sample. Without `isDrop`, AIMD sees overload only through latency above
   its `timeout`.

3. **`lease` must exceed the longest call.** A call that outlives its lease
   lost its slot already and is counted as a drop.

4. **Keep `minLimit` above the slots long calls keep held.** The limit learns
   only from admitted calls; a floor at or below the held slots starves it.

5. **Stores fail closed.** A busy APCu lock rejects the call; a Redis error is
   thrown from `call()`. Catch `BulkheadFullException` (or use
   `LoadSheddingMiddleware`, 503 + `Retry-After`) and degrade — never retry in a
   tight loop.

6. **`name` must match `/^[A-Za-z0-9_.:-]+\z/`** — it becomes an APCu/Redis key.

7. **`withShare(percent:)` is a ceiling, not a reservation.** Background calls
   are shed first and may get nothing while important ones fill the limit. Keep
   the share above 50, or the limit cannot grow on background load alone.

8. **`WaitPolicy` blocks the PHP worker.** Keep `maxWait` short under PHP-FPM;
   leave it out with `InMemoryAdaptiveStore` in a synchronous process, where
   nobody can free a slot during the wait.

## Canonical usage

```php
use Rasuvaeff\Bulkhead\BulkheadFullException;
use Rasuvaeff\ConcurrencyLimits\{AdaptiveBulkhead, AimdLimit, ApcuAdaptiveStore, WaitPolicy};
use Rasuvaeff\Duration\Duration;

$bulkhead = new AdaptiveBulkhead(
    name: 'payments-api',
    algorithm: new AimdLimit(timeout: Duration::millis(300)),
    store: new ApcuAdaptiveStore(),       // RedisAdaptiveStore(new PhpRedisScriptRunner($redis)) for a cluster
    lease: Duration::seconds(30),         // > longest call
    isDrop: static fn(\Throwable $e): bool => $e instanceof TimeoutException,
    wait: new WaitPolicy(maxWait: Duration::millis(200)), // optional
);
$batch = $bulkhead->withShare(percent: 60); // same limit and slots, shed first

try {
    $result = $bulkhead->call(static fn() => $client->charge($order));
} catch (BulkheadFullException $e) {
    // $e->maxConcurrent is the part of the limit this call could use — degrade gracefully
}
```

## Full API

Every constructor option, the `AdaptiveStore` contract, the Redis runners,
`LimitObserver` and the algorithms' parameters ship with the package: read
`vendor/rasuvaeff/concurrency-limits/llms.txt` before guessing a method name.
