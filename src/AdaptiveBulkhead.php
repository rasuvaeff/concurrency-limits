<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

use Rasuvaeff\Bulkhead\Bulkhead;
use Rasuvaeff\Bulkhead\BulkheadFullException;
use Rasuvaeff\Bulkhead\BulkheadStore;
use Rasuvaeff\Duration\Duration;

/**
 * A bulkhead whose limit follows latency and overload instead of being fixed.
 *
 * Each call reads the current limit, takes a slot from the {@see BulkheadStore}
 * under that limit (fast-fail: no waiting), runs the callback and records a
 * {@see Sample} — round trip, inflight at start, dropped or not — into the
 * {@see LimitStateStore}. Every closed window lets the {@see LimitAlgorithm}
 * move the limit.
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
    /** Same as `rasuvaeff/bulkhead`: the name becomes a Redis/APCu key. */
    private const string NAME_PATTERN = '/^[A-Za-z0-9_.:-]+\z/';

    /** @var non-empty-string */
    private string $name;
    private WindowPolicy $window;
    /** @var \Closure(\Throwable): bool */
    private \Closure $isDrop;
    /** @var \Closure(): int */
    private \Closure $clock;

    /**
     * @param Duration $lease TTL of a held slot; a call running longer counts as overload
     * @param (\Closure(\Throwable): bool)|null $isDrop which exceptions signal overload; default: none
     * @param (\Closure(): int)|null $clock monotonic microseconds; default: `hrtime()`
     */
    public function __construct(
        string $name,
        private LimitAlgorithm $algorithm,
        private BulkheadStore $slots,
        private LimitStateStore $states,
        private Duration $lease,
        ?WindowPolicy $window = null,
        ?\Closure $isDrop = null,
        ?\Closure $clock = null,
    ) {
        if ($name === '' || preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid limiter name "%s"', $name));
        }

        if (!$lease->isPositive()) {
            throw new \InvalidArgumentException('Lease must be greater than zero');
        }

        $this->name = $name;
        $this->window = $window ?? new WindowPolicy();
        $this->isDrop = $isDrop ?? static fn(\Throwable $e): bool => false;
        $this->clock = $clock ?? static fn(): int => intdiv(hrtime(as_number: true), 1_000);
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
        $limit = $this->limit();
        $token = $this->slots->tryAcquire(name: $this->name, maxConcurrent: $limit, lease: $this->lease);

        if ($token === null) {
            throw new BulkheadFullException(
                name: $this->name,
                maxConcurrent: $limit,
                waited: Duration::zero(),
                lease: $this->lease,
            );
        }

        $inflight = max(1, $this->slots->activeCount(name: $this->name));
        $startedAt = ($this->clock)();

        try {
            $result = $callback();
        } catch (\Throwable $e) {
            $this->slots->release(name: $this->name, token: $token);

            $this->record(startedAt: $startedAt, inflight: $inflight, dropped: ($this->isDrop)($e) ? true : null);

            throw $e;
        }

        $this->slots->release(name: $this->name, token: $token);
        $this->record(startedAt: $startedAt, inflight: $inflight, dropped: false);

        return $result;
    }

    #[\Override]
    public function availableSlots(): int
    {
        return max(0, $this->limit() - $this->slots->activeCount(name: $this->name));
    }

    /**
     * @return positive-int
     */
    public function limit(): int
    {
        $state = $this->states->get(name: $this->name);

        return $state instanceof LimitState ? $state->limit() : $this->algorithm->initial()->limit();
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
    private function record(int $startedAt, int $inflight, ?bool $dropped): void
    {
        $now = ($this->clock)();
        $rtt = max(0, $now - $startedAt);
        $overran = $rtt >= $this->lease->toMicros();

        if ($dropped === null && !$overran) {
            return;
        }

        $sample = new Sample(
            rttMicros: $rtt,
            inflight: $inflight,
            dropped: $dropped === true || $overran,
        );

        $this->states->update(
            name: $this->name,
            mutator: fn(?LimitState $state): LimitState => ($state ?? LimitState::initial($this->algorithm))->record(
                sample: $sample,
                nowMicros: $now,
                policy: $this->window,
                algorithm: $this->algorithm,
            ),
        );
    }
}
