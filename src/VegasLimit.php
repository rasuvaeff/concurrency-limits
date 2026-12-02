<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

use Rasuvaeff\ConcurrencyLimits\Internal\LimitBounds;

/**
 * Delay-based limit after TCP Vegas — a port of Netflix concurrency-limits
 * `VegasLimit` (its default algorithm).
 *
 * It keeps the lowest round trip seen as the no-load baseline and estimates
 * the queue as `ceil(limit × (1 − baseline / rtt))`. With `L = log10root(limit)`
 * (at least 1): queue ≤ L → `limit + 6L`; queue < 3L → `limit + L`;
 * queue > 6L → `limit − L`; a drop → `limit − L`; otherwise unchanged. Like AIMD
 * it does not grow while less than half the limit is in use. Every
 * `jitter × probeMultiplier × limit` windows (jitter in [0.5, 1)) the baseline
 * is reset to the current round trip, so a baseline from a quieter past does
 * not hold the limit down for ever.
 *
 * Differs from Netflix: a window with a zero round trip leaves the estimate
 * untouched (Netflix throws; such a window says nothing about queueing), and
 * $minLimit is configurable (Netflix clamps at 1, the default here).
 *
 * @api
 */
final readonly class VegasLimit implements LimitAlgorithm
{
    private LimitBounds $bounds;
    /** @var \Closure(): float */
    private \Closure $jitter;

    /**
     * @param float $smoothing weight of the new limit, 0 < smoothing ≤ 1
     * @param int $probeMultiplier windows per unit of limit between baseline probes, ≥ 1
     * @param (\Closure(): float)|null $jitter source of probe jitter in [0.5, 1); default: random
     */
    public function __construct(
        int $initialLimit = 20,
        int $minLimit = 1,
        int $maxLimit = 1000,
        private float $smoothing = 1.0,
        private int $probeMultiplier = 30,
        ?\Closure $jitter = null,
    ) {
        $this->bounds = new LimitBounds(initial: $initialLimit, min: $minLimit, max: $maxLimit);

        if (!($smoothing > 0.0) || !($smoothing <= 1.0)) {
            throw new \InvalidArgumentException('Smoothing must be within (0, 1]');
        }

        if ($probeMultiplier < 1) {
            throw new \InvalidArgumentException('Probe multiplier must be greater than or equal to 1');
        }

        $this->jitter = $jitter ?? static fn(): float => (new \Random\Randomizer())->getFloat(0.5, 1.0);
    }

    #[\Override]
    public function initial(): LimitEstimate
    {
        return new LimitEstimate(limit: (float) $this->bounds->initial, probeJitter: ($this->jitter)());
    }

    #[\Override]
    public function update(LimitEstimate $estimate, Sample $sample): LimitEstimate
    {
        $rtt = $sample->rttMicros;
        if ($rtt === 0) {
            return $estimate;
        }

        $limit = $estimate->limit;
        $probeCount = $estimate->probeCount + 1;

        if ($estimate->probeJitter * (float) $this->probeMultiplier * $limit <= (float) $probeCount) {
            return new LimitEstimate(limit: $limit, baselineRttMicros: $rtt, probeJitter: ($this->jitter)());
        }

        $baseline = $estimate->baselineRttMicros;
        if ($baseline === 0 || $rtt < $baseline) {
            return $this->with($estimate, limit: $limit, baseline: $rtt, probeCount: $probeCount);
        }

        $step = (float) $this->log10Root((int) $limit);
        $queue = (int) ceil($limit * (1.0 - (float) $baseline / (float) $rtt));

        if ($sample->dropped) {
            $next = $limit - $step;
        } elseif ($sample->inflight * 2 < $limit) {
            return $this->with($estimate, limit: $limit, baseline: $baseline, probeCount: $probeCount);
        } elseif ($queue <= $step) {
            $next = $limit + 6.0 * $step;
        } elseif ($queue < 3.0 * $step) {
            $next = $limit + $step;
        } elseif ($queue > 6.0 * $step) {
            $next = $limit - $step;
        } else {
            return $this->with($estimate, limit: $limit, baseline: $baseline, probeCount: $probeCount);
        }

        $next = (1.0 - $this->smoothing) * $limit + $this->smoothing * $this->bounds->clamp($next);

        return $this->with($estimate, limit: $next, baseline: $baseline, probeCount: $probeCount);
    }

    /**
     * Netflix `Log10RootIntFunction`: `max(1, (int) log10(n))`; the limit is
     * always ≥ 1, so `log10` never sees 0.
     *
     * @return positive-int
     */
    private function log10Root(int $n): int
    {
        return max(1, (int) log10((float) $n));
    }

    /**
     * @param int<0, max> $baseline
     * @param int<0, max> $probeCount
     */
    private function with(LimitEstimate $estimate, float $limit, int $baseline, int $probeCount): LimitEstimate
    {
        return new LimitEstimate(
            limit: $limit,
            baselineRttMicros: $baseline,
            probeCount: $probeCount,
            probeJitter: $estimate->probeJitter,
        );
    }
}
