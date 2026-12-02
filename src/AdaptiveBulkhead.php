<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

use Rasuvaeff\Bulkhead\Bulkhead;
use Rasuvaeff\Bulkhead\BulkheadFullException;
use Rasuvaeff\ConcurrencyLimits\Internal\MonotonicClock;
use Rasuvaeff\Duration\Duration;

/**
 * A bulkhead whose limit follows latency and overload instead of being fixed.
 *
 * Each call asks the {@see AdaptiveStore} for a slot under the current limit
 * (fast-fail: no waiting), runs the callback and releases the slot together
 * with a {@see Sample} — round trip, inflight at start, dropped or not. The
 * caller whose sample closes a window applies the {@see LimitAlgorithm} to it
 * and publishes the new estimate.
 *
 * What counts as a sample:
 * - success: dropped = false;
 * - an exception $isDrop accepts (timeouts, 503 from downstream): dropped = true;
 * - any other exception: no sample — a validation error says nothing about
 *   load — unless the call also outlived its lease;
 * - a call that outlived its $lease: dropped = true with its real round trip —
 *   its slot was already reclaimed, so concurrency had exceeded the limit.
 *
 * Implements {@see Bulkhead} and throws {@see BulkheadFullException}, so it
 * plugs into `rasuvaeff/resilience` `Pipeline::bulkhead()` unchanged.
 *
 * @api
 */
final readonly class AdaptiveBulkhead implements Bulkhead
{
    /** Same as `rasuvaeff/bulkhead`, minus braces: the name becomes a Redis/APCu key. */
    private const string NAME_PATTERN = '/^[A-Za-z0-9_.:-]+\z/';

    /** Publish attempts per closed window; a window that loses every race is dropped. */
    private const int PUBLISH_ATTEMPTS = 3;

    /** @var non-empty-string */
    private string $name;
    /** @var positive-int */
    private int $initialLimit;
    private WindowPolicy $window;
    /** @var \Closure(\Throwable): bool */
    private \Closure $isDrop;
    /** @var \Closure(): int */
    private \Closure $clock;

    /**
     * @param Duration $lease TTL of a held slot; a call running longer counts as overload
     * @param (\Closure(\Throwable): bool)|null $isDrop which exceptions signal overload; default: none
     * @param (\Closure(): int)|null $clock monotonic microseconds for round trips; default: `hrtime()`
     */
    public function __construct(
        string $name,
        private LimitAlgorithm $algorithm,
        private AdaptiveStore $store,
        private Duration $lease,
        ?WindowPolicy $window = null,
        ?\Closure $isDrop = null,
        ?\Closure $clock = null,
        private ?LimitObserver $observer = null,
    ) {
        if ($name === '' || preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new \InvalidArgumentException(\sprintf('Invalid limiter name "%s"', $name));
        }

        if (!$lease->isPositive()) {
            throw new \InvalidArgumentException('Lease must be greater than zero');
        }

        $this->name = $name;
        $this->initialLimit = $algorithm->initial()->limit();
        $this->window = $window ?? new WindowPolicy();
        $this->isDrop = $isDrop ?? static fn(\Throwable $e): bool => false;
        $this->clock = $clock ?? MonotonicClock::micros(...);
    }

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @throws BulkheadFullException when every slot under the current limit is taken
     *
     * @return T
     */
    #[\Override]
    public function call(callable $callback): mixed
    {
        $admission = $this->store->acquire(name: $this->name, initialLimit: $this->initialLimit, lease: $this->lease);

        if ($admission->token === null) {
            throw new BulkheadFullException(
                name: $this->name,
                maxConcurrent: $admission->limit,
                waited: Duration::zero(),
                lease: $this->lease,
            );
        }

        $inflight = max(1, $admission->inflight);
        $startedAt = ($this->clock)();

        try {
            $result = $callback();
        } catch (\Throwable $e) {
            $this->finish(token: $admission->token, startedAt: $startedAt, inflight: $inflight, dropped: ($this->isDrop)($e) ? true : null);

            throw $e;
        }

        $this->finish(token: $admission->token, startedAt: $startedAt, inflight: $inflight, dropped: false);

        return $result;
    }

    #[\Override]
    public function availableSlots(): int
    {
        return max(0, $this->limit() - $this->store->activeCount(name: $this->name));
    }

    /**
     * @return positive-int
     */
    public function limit(): int
    {
        return $this->store->limit(name: $this->name, initialLimit: $this->initialLimit);
    }

    /**
     * @return non-empty-string
     */
    public function name(): string
    {
        return $this->name;
    }

    /**
     * @param positive-int $inflight
     * @param ?bool $dropped null: an exception that is not overload — recorded
     *                       only if the call outlived its lease
     */
    private function finish(string $token, int $startedAt, int $inflight, ?bool $dropped): void
    {
        $rtt = max(0, ($this->clock)() - $startedAt);
        $overran = $rtt >= $this->lease->toMicros();

        $sample = $dropped === null && !$overran ? null : new Sample(
            rttMicros: $rtt,
            inflight: $inflight,
            dropped: $dropped === true || $overran,
        );

        $closed = $this->store->release(name: $this->name, token: $token, sample: $sample, policy: $this->window);

        if ($closed instanceof ClosedWindow) {
            $this->publish($closed);
        }
    }

    private function publish(ClosedWindow $closed): void
    {
        $basis = $closed->basis;

        for ($attempt = 0; $attempt < self::PUBLISH_ATTEMPTS; ++$attempt) {
            $previous = $basis->estimate ?? $this->algorithm->initial();
            $next = $this->algorithm->update(estimate: $previous, sample: $closed->aggregate);
            $conflict = $this->store->publish(name: $this->name, expectedVersion: $basis->version, estimate: $next);

            if (!$conflict instanceof \Rasuvaeff\ConcurrencyLimits\EstimateSnapshot) {
                if ($this->observer instanceof \Rasuvaeff\ConcurrencyLimits\LimitObserver && $next->limit() !== $previous->limit()) {
                    $this->observer->limitChanged(name: $this->name, previous: $previous->limit(), current: $next->limit());
                }

                return;
            }

            $basis = $conflict;
        }
    }
}
