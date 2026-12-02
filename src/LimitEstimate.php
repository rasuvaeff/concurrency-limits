<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

/**
 * What a {@see LimitAlgorithm} carries from one window to the next: the
 * fractional limit estimate plus the few measurements an algorithm keeps.
 *
 * Fields an algorithm does not use stay at their defaults: AIMD reads only
 * `$limit`, Vegas adds the no-load round trip and its probe counter, Gradient2
 * the long-term round trip average.
 *
 * @api
 */
final readonly class LimitEstimate
{
    /**
     * @param float $limit the estimate; the enforced limit is {@see limit()}
     * @param int<0, max> $baselineRttMicros Vegas: lowest round trip seen since the last probe; 0 = none yet
     * @param int<0, max> $probeCount Vegas: windows since the last probe
     * @param float $probeJitter Vegas: in [0.5, 1), drawn at every probe
     * @param float $longRttMicros Gradient2: long-term average round trip
     * @param int<0, max> $longRttSamples Gradient2: windows folded into the warm-up average so far
     * @param float $longRttSumMicros Gradient2: their round trips summed (the warm-up average is sum / samples)
     */
    public function __construct(
        public float $limit,
        public int $baselineRttMicros = 0,
        public int $probeCount = 0,
        public float $probeJitter = 1.0,
        public float $longRttMicros = 0.0,
        public int $longRttSamples = 0,
        public float $longRttSumMicros = 0.0,
    ) {
        if (!($limit >= 1.0) || is_infinite($limit)) {
            throw new \InvalidArgumentException('Limit estimate must be a finite number greater than or equal to 1');
        }
    }

    /**
     * @return positive-int the enforced limit: the estimate truncated
     */
    public function limit(): int
    {
        return max(1, (int) $this->limit);
    }
}
