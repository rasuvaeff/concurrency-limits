<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Internal;

use Rasuvaeff\ConcurrencyLimits\Admission;
use Rasuvaeff\ConcurrencyLimits\AdmissionRequest;
use Rasuvaeff\ConcurrencyLimits\ClosedWindow;
use Rasuvaeff\ConcurrencyLimits\EstimateSnapshot;
use Rasuvaeff\ConcurrencyLimits\LimitEstimate;
use Rasuvaeff\ConcurrencyLimits\Sample;
use Rasuvaeff\ConcurrencyLimits\SampleWindow;
use Rasuvaeff\ConcurrencyLimits\WindowPolicy;

/**
 * Everything a single-host store keeps for one name, with the store operations
 * as pure transitions. `RedisAdaptiveStore`'s Lua mirrors these rules.
 *
 * @internal
 */
final readonly class StoreRecord
{
    public SampleWindow $window;

    /**
     * @param array<non-empty-string, int> $slots token => lease expiry, store-clock microseconds
     * @param int<0, max> $version
     */
    public function __construct(
        public array $slots = [],
        public ?LimitEstimate $estimate = null,
        public int $version = 0,
        ?SampleWindow $window = null,
    ) {
        $this->window = $window ?? new SampleWindow();
    }

    /**
     * @param positive-int $initialLimit
     *
     * @return positive-int
     */
    public function limit(int $initialLimit): int
    {
        return $this->estimate?->limit() ?? $initialLimit;
    }

    /**
     * @return int<0, max>
     */
    public function activeCount(int $nowMicros): int
    {
        return \count($this->liveSlots($nowMicros));
    }

    /**
     * @param non-empty-string $token
     *
     * @return array{self, Admission}
     */
    public function acquire(AdmissionRequest $request, int $nowMicros, string $token): array
    {
        $slots = $this->liveSlots($nowMicros);
        $limit = $this->limit($request->initialLimit);
        $allowed = $request->allowed($limit);

        if (\count($slots) >= $allowed) {
            return [$this->withSlots($slots), Admission::rejected(limit: $limit, allowed: $allowed)];
        }

        $slots[$token] = $nowMicros + $request->lease->toMicros();

        return [$this->withSlots($slots), Admission::admitted(token: $token, limit: $limit, inflight: \count($slots), allowed: $allowed)];
    }

    /**
     * @return array{self, ?ClosedWindow}
     */
    public function release(string $token, ?Sample $sample, WindowPolicy $policy, int $nowMicros): array
    {
        $slots = $this->liveSlots($nowMicros);
        unset($slots[$token]);

        if (!$sample instanceof \Rasuvaeff\ConcurrencyLimits\Sample) {
            return [$this->withSlots($slots), null];
        }

        $window = $this->window->add(sample: $sample, nowMicros: $nowMicros);

        if (!$window->isReady(policy: $policy, nowMicros: $nowMicros)) {
            return [new self(slots: $slots, estimate: $this->estimate, version: $this->version, window: $window), null];
        }

        return [
            new self(slots: $slots, estimate: $this->estimate, version: $this->version),
            new ClosedWindow(aggregate: $window->aggregate(), basis: $this->snapshot()),
        ];
    }

    /**
     * @param int<0, max> $expectedVersion
     *
     * @return array{self, ?EstimateSnapshot}
     */
    public function publish(int $expectedVersion, LimitEstimate $estimate): array
    {
        if ($expectedVersion !== $this->version) {
            return [$this, $this->snapshot()];
        }

        return [new self(slots: $this->slots, estimate: $estimate, version: $this->version + 1, window: $this->window), null];
    }

    public function snapshot(): EstimateSnapshot
    {
        return new EstimateSnapshot(estimate: $this->estimate, version: $this->version);
    }

    /**
     * @return array<non-empty-string, int>
     */
    private function liveSlots(int $nowMicros): array
    {
        return array_filter($this->slots, static fn(int $expiresAt): bool => $expiresAt > $nowMicros);
    }

    /**
     * @param array<non-empty-string, int> $slots
     */
    private function withSlots(array $slots): self
    {
        return new self(slots: $slots, estimate: $this->estimate, version: $this->version, window: $this->window);
    }
}
