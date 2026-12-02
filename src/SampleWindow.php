<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

/**
 * Accumulates samples between two limit updates: count, summed round trip,
 * peak inflight, whether anything dropped, and when the first sample arrived.
 *
 * @api
 */
final readonly class SampleWindow
{
    /**
     * @param int<0, max> $count
     * @param int<0, max> $rttSumMicros
     * @param int<0, max> $maxInflight
     * @param ?int $startedAtMicros clock reading of the first sample; null while empty
     */
    public function __construct(
        public int $count = 0,
        public int $rttSumMicros = 0,
        public int $maxInflight = 0,
        public bool $dropped = false,
        public ?int $startedAtMicros = null,
    ) {}

    public function add(Sample $sample, int $nowMicros): self
    {
        return new self(
            count: $this->count + 1,
            rttSumMicros: $this->rttSumMicros + $sample->rttMicros,
            maxInflight: max($this->maxInflight, $sample->inflight),
            dropped: $this->dropped || $sample->dropped,
            startedAtMicros: $this->startedAtMicros ?? $nowMicros,
        );
    }

    public function isReady(WindowPolicy $policy, int $nowMicros): bool
    {
        if ($this->startedAtMicros === null || $this->count < $policy->size) {
            return false;
        }

        return $nowMicros - $this->startedAtMicros >= $policy->minDurationMicros;
    }

    /**
     * @throws \LogicException when the window holds no sample
     */
    public function aggregate(): Sample
    {
        if ($this->count === 0) {
            throw new \LogicException('Cannot aggregate an empty window');
        }

        return new Sample(
            rttMicros: intdiv($this->rttSumMicros, $this->count),
            inflight: max(1, $this->maxInflight),
            dropped: $this->dropped,
        );
    }
}
