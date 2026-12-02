<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

use Rasuvaeff\Duration\Duration;

/**
 * Additive increase, multiplicative decrease — a port of Netflix
 * concurrency-limits `AIMDLimit`.
 *
 * A dropped window, or one whose average round trip exceeds $timeout, cuts
 * the limit to `floor(limit × backoffRatio)`. Otherwise the limit grows by one,
 * but only while the window actually used at least half of it: an idle limiter
 * does not drift upward. The result is clamped to [$minLimit, $maxLimit].
 *
 * Differs from Netflix on purpose: $minLimit defaults to 1 (Netflix: 20, equal
 * to the initial limit, which leaves no room to shed below the start), and
 * $timeout has no default — it is the latency budget that turns slowness into
 * a decrease, and the Netflix default of 5 s is one a PHP handler almost never
 * reaches, which would leave the limit pinned at $maxLimit.
 *
 * @api
 */
final readonly class AimdLimit implements LimitAlgorithm
{
    /** @var positive-int */
    private int $initialLimit;
    /** @var positive-int */
    private int $minLimit;
    /** @var positive-int */
    private int $maxLimit;
    /** @var positive-int */
    private int $timeoutMicros;

    /**
     * @param Duration $timeout a window averaging longer than this counts as overload
     * @param float    $backoffRatio multiplier applied on overload, 0.5 ≤ ratio < 1
     */
    public function __construct(
        Duration $timeout,
        int $initialLimit = 20,
        int $minLimit = 1,
        int $maxLimit = 200,
        private float $backoffRatio = 0.9,
    ) {
        if ($minLimit < 1) {
            throw new \InvalidArgumentException('Min limit must be greater than or equal to 1');
        }

        if ($maxLimit < $minLimit) {
            throw new \InvalidArgumentException('Max limit must be greater than or equal to min limit');
        }

        if ($initialLimit < $minLimit || $initialLimit > $maxLimit) {
            throw new \InvalidArgumentException('Initial limit must be within [min limit, max limit]');
        }

        if ($backoffRatio < 0.5 || $backoffRatio >= 1.0) {
            throw new \InvalidArgumentException('Backoff ratio must be within [0.5, 1)');
        }

        $timeoutMicros = $timeout->toMicros();
        if ($timeoutMicros < 1) {
            throw new \InvalidArgumentException('Timeout must be greater than zero');
        }

        $this->minLimit = $minLimit;
        $this->initialLimit = max($initialLimit, $minLimit);
        $this->maxLimit = max($maxLimit, $minLimit);
        $this->timeoutMicros = $timeoutMicros;
    }

    #[\Override]
    public function initialLimit(): int
    {
        return $this->initialLimit;
    }

    #[\Override]
    public function update(int $limit, Sample $sample): int
    {
        if ($sample->dropped || $sample->rttMicros > $this->timeoutMicros) {
            $limit = (int) floor((float) $limit * $this->backoffRatio);
        } elseif ($sample->inflight * 2 >= $limit) {
            ++$limit;
        }

        return min($this->maxLimit, max($this->minLimit, $limit));
    }
}
