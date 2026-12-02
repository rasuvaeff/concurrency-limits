<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

use Rasuvaeff\ConcurrencyLimits\Internal\MonotonicClock;
use Rasuvaeff\ConcurrencyLimits\Internal\StoreRecord;
use Rasuvaeff\Duration\Duration;

/**
 * State of one PHP process. Adapts only where the process outlives a request
 * (RoadRunner, Swoole, CLI workers, tests); under PHP-FPM every request starts
 * from the initial limit.
 *
 * @api
 */
final class InMemoryAdaptiveStore implements AdaptiveStore
{
    /** @var array<string, StoreRecord> */
    private array $records = [];

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): int)|null $clock monotonic microseconds; default `hrtime()`
     */
    public function __construct(?\Closure $clock = null)
    {
        $this->clock = $clock ?? MonotonicClock::micros(...);
    }

    #[\Override]
    public function acquire(string $name, int $initialLimit, Duration $lease): Admission
    {
        [$this->records[$name], $admission] = $this->record($name)->acquire(
            initialLimit: $initialLimit,
            lease: $lease,
            nowMicros: ($this->clock)(),
            token: bin2hex(random_bytes(16)),
        );

        return $admission;
    }

    #[\Override]
    public function release(string $name, string $token, ?Sample $sample, WindowPolicy $policy): ?ClosedWindow
    {
        [$this->records[$name], $closed] = $this->record($name)->release(
            token: $token,
            sample: $sample,
            policy: $policy,
            nowMicros: ($this->clock)(),
        );

        return $closed;
    }

    #[\Override]
    public function publish(string $name, int $expectedVersion, LimitEstimate $estimate): ?EstimateSnapshot
    {
        [$this->records[$name], $conflict] = $this->record($name)->publish(expectedVersion: $expectedVersion, estimate: $estimate);

        return $conflict;
    }

    #[\Override]
    public function limit(string $name, int $initialLimit): int
    {
        return $this->record($name)->limit($initialLimit);
    }

    #[\Override]
    public function activeCount(string $name): int
    {
        return $this->record($name)->activeCount(($this->clock)());
    }

    private function record(string $name): StoreRecord
    {
        return $this->records[$name] ?? new StoreRecord();
    }
}
