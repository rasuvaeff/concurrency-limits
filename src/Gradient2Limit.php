<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

use Rasuvaeff\ConcurrencyLimits\Internal\LimitBounds;

/**
 * Gradient of a long-term against the current round trip — a port of Netflix
 * concurrency-limits `Gradient2Limit`.
 *
 * The long-term round trip is a plain average over the first 10 windows (a
 * 5% cut during them is undone by the next window, as in Netflix), then
 * an exponential average over $longWindow windows. Each window:
 * `gradient = clamp(rttTolerance × long / current, 0.5, 1)`,
 * `limit = limit × gradient + queueSize`, smoothed by $smoothing and clamped.
 * When the long average is more than twice the current round trip (latency
 * came back after a long overload) it is cut by 5% per window so the limit
 * recovers without waiting for the average. It does not grow while less than
 * half the limit is in use, and it ignores `dropped`: it sees overload only
 * through latency.
 *
 * Differs from Netflix: $minLimit defaults to 1 (Netflix: 20, equal to the
 * initial limit).
 *
 * @api
 */
final readonly class Gradient2Limit implements LimitAlgorithm
{
    private const int WARMUP_WINDOWS = 10;

    private LimitBounds $bounds;
    private float $longFactor;

    /**
     * @param float $smoothing weight of the new limit, 0 < smoothing ≤ 1
     * @param int $queueSize headroom added on top of the gradient, ≥ 0
     * @param int $longWindow windows in the long-term exponential average, ≥ 1
     * @param float $rttTolerance how much slower than the long average still counts as healthy, ≥ 1
     */
    public function __construct(
        int $initialLimit = 20,
        int $minLimit = 1,
        int $maxLimit = 200,
        private float $smoothing = 0.2,
        private int $queueSize = 4,
        int $longWindow = 600,
        private float $rttTolerance = 1.5,
    ) {
        $this->bounds = new LimitBounds(initial: $initialLimit, min: $minLimit, max: $maxLimit);

        if (!($smoothing > 0.0) || !($smoothing <= 1.0)) {
            throw new \InvalidArgumentException('Smoothing must be within (0, 1]');
        }

        if ($queueSize < 0) {
            throw new \InvalidArgumentException('Queue size must be greater than or equal to 0');
        }

        if ($longWindow < 1) {
            throw new \InvalidArgumentException('Long window must be greater than or equal to 1');
        }

        if (!($rttTolerance >= 1.0) || is_infinite($rttTolerance)) {
            throw new \InvalidArgumentException('Round trip tolerance must be greater than or equal to 1');
        }

        $this->longFactor = 2.0 / (float) ($longWindow + 1);
    }

    #[\Override]
    public function initial(): LimitEstimate
    {
        return new LimitEstimate(limit: (float) $this->bounds->initial);
    }

    #[\Override]
    public function update(LimitEstimate $estimate, Sample $sample): LimitEstimate
    {
        $limit = $estimate->limit;
        $short = (float) $sample->rttMicros;

        $samples = $estimate->longRttSamples;
        $sum = $estimate->longRttSumMicros;
        if ($samples < self::WARMUP_WINDOWS) {
            ++$samples;
            $sum += $short;
            $long = $sum / (float) $samples;
        } else {
            $long = $estimate->longRttMicros * (1.0 - $this->longFactor) + $short * $this->longFactor;
        }

        $ratio = fdiv($long, $short);
        $decayedLong = $ratio > 2.0 ? $long * 0.95 : $long;

        if ((float) $sample->inflight < $limit / 2.0) {
            return new LimitEstimate(limit: $limit, longRttMicros: $decayedLong, longRttSamples: $samples, longRttSumMicros: $sum);
        }

        $gradient = max(0.5, min(1.0, $this->rttTolerance * $ratio));
        $next = $limit * $gradient + (float) $this->queueSize;
        $next = $limit * (1.0 - $this->smoothing) + $next * $this->smoothing;

        return new LimitEstimate(
            limit: $this->bounds->clamp($next),
            longRttMicros: $decayedLong,
            longRttSamples: $samples,
            longRttSumMicros: $sum,
        );
    }
}
