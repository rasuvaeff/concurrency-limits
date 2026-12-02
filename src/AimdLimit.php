<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

use Rasuvaeff\ConcurrencyLimits\Internal\LimitBounds;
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
    private LimitBounds $bounds;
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
        $this->bounds = new LimitBounds(initial: $initialLimit, min: $minLimit, max: $maxLimit);

        if ($backoffRatio < 0.5 || $backoffRatio >= 1.0) {
            throw new \InvalidArgumentException('Backoff ratio must be within [0.5, 1)');
        }

        $timeoutMicros = $timeout->toMicros();
        if ($timeoutMicros < 1) {
            throw new \InvalidArgumentException('Timeout must be greater than zero');
        }

        $this->timeoutMicros = $timeoutMicros;
    }

    #[\Override]
    public function initial(): LimitEstimate
    {
        return new LimitEstimate(limit: (float) $this->bounds->initial);
    }

    #[\Override]
    public function update(LimitEstimate $estimate, Sample $sample): LimitEstimate
    {
        $limit = $estimate->limit();

        if ($sample->dropped || $sample->rttMicros > $this->timeoutMicros) {
            $limit = (int) floor((float) $limit * $this->backoffRatio);
        } elseif ($sample->inflight * 2 >= $limit) {
            ++$limit;
        }

        return new LimitEstimate(limit: $this->bounds->clamp((float) $limit));
    }
}
