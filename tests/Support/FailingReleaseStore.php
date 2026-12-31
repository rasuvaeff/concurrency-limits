<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests\Support;

use Rasuvaeff\ConcurrencyLimits\AdaptiveStore;
use Rasuvaeff\ConcurrencyLimits\Admission;
use Rasuvaeff\ConcurrencyLimits\AdmissionRequest;
use Rasuvaeff\ConcurrencyLimits\ClosedWindow;
use Rasuvaeff\ConcurrencyLimits\EstimateSnapshot;
use Rasuvaeff\ConcurrencyLimits\LimitEstimate;
use Rasuvaeff\ConcurrencyLimits\Sample;
use Rasuvaeff\ConcurrencyLimits\WindowPolicy;

/**
 * A store that goes away while the call runs.
 */
final readonly class FailingReleaseStore implements AdaptiveStore
{
    public function __construct(
        private AdaptiveStore $inner,
    ) {}

    #[\Override]
    public function acquire(string $name, AdmissionRequest $request): Admission
    {
        return $this->inner->acquire($name, $request);
    }

    #[\Override]
    public function release(string $name, string $token, ?Sample $sample, WindowPolicy $policy): ?ClosedWindow
    {
        throw new \RuntimeException('connection lost');
    }

    #[\Override]
    public function publish(string $name, int $expectedVersion, LimitEstimate $estimate): ?EstimateSnapshot
    {
        return $this->inner->publish($name, $expectedVersion, $estimate);
    }

    #[\Override]
    public function limit(string $name, int $initialLimit): int
    {
        return $this->inner->limit($name, $initialLimit);
    }

    #[\Override]
    public function activeCount(string $name): int
    {
        return $this->inner->activeCount($name);
    }
}
