<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests\Support;

use Rasuvaeff\ConcurrencyLimits\AdaptiveStore;
use Rasuvaeff\ConcurrencyLimits\Admission;
use Rasuvaeff\ConcurrencyLimits\AdmissionRequest;
use Rasuvaeff\ConcurrencyLimits\ClosedWindow;
use Rasuvaeff\ConcurrencyLimits\EstimateSnapshot;
use Rasuvaeff\ConcurrencyLimits\InMemoryAdaptiveStore;
use Rasuvaeff\ConcurrencyLimits\LimitEstimate;
use Rasuvaeff\ConcurrencyLimits\Sample;
use Rasuvaeff\ConcurrencyLimits\WindowPolicy;
use Rasuvaeff\Duration\Duration;

/**
 * An {@see InMemoryAdaptiveStore} that remembers what the bulkhead handed it,
 * and can be told to lose the next publish races.
 */
final class RecordingStore implements AdaptiveStore
{
    /** @var list<?Sample> */
    public array $released = [];

    /** @var list<LimitEstimate> */
    public array $published = [];

    public int $conflictsToSimulate = 0;

    public readonly InMemoryAdaptiveStore $inner;

    public function __construct(FakeClock $clock)
    {
        $this->inner = new InMemoryAdaptiveStore(clock: $clock->now(...));
    }

    /**
     * Holds a slot outside the bulkhead under test.
     *
     * @param positive-int $initialLimit
     */
    public function hold(string $name = 'svc', int $initialLimit = 100): void
    {
        $this->inner->acquire(name: $name, request: new AdmissionRequest(initialLimit: $initialLimit, lease: Duration::seconds(1000)));
    }

    #[\Override]
    public function acquire(string $name, AdmissionRequest $request): Admission
    {
        return $this->inner->acquire(name: $name, request: $request);
    }

    #[\Override]
    public function release(string $name, string $token, ?Sample $sample, WindowPolicy $policy): ?ClosedWindow
    {
        $this->released[] = $sample;

        return $this->inner->release(name: $name, token: $token, sample: $sample, policy: $policy);
    }

    #[\Override]
    public function publish(string $name, int $expectedVersion, LimitEstimate $estimate): ?EstimateSnapshot
    {
        $this->published[] = $estimate;

        if ($this->conflictsToSimulate > 0) {
            --$this->conflictsToSimulate;

            return new EstimateSnapshot(estimate: new LimitEstimate(limit: 50.0), version: $expectedVersion);
        }

        return $this->inner->publish(name: $name, expectedVersion: $expectedVersion, estimate: $estimate);
    }

    #[\Override]
    public function limit(string $name, int $initialLimit): int
    {
        return $this->inner->limit(name: $name, initialLimit: $initialLimit);
    }

    #[\Override]
    public function activeCount(string $name): int
    {
        return $this->inner->activeCount(name: $name);
    }
}
