<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

use Rasuvaeff\Duration\Duration;

/**
 * When a {@see SampleWindow} is folded into one sample: after at least $size
 * samples AND at least $minDuration since its first sample. Both, not either —
 * a count-only window closes every few requests under load and lets an
 * additive algorithm race to its maximum.
 *
 * Defaults follow Netflix `WindowedLimit` (10 samples, 1 second).
 *
 * @api
 */
final readonly class WindowPolicy
{
    /** @var positive-int */
    public int $size;
    /** @var int<0, max> */
    public int $minDurationMicros;

    public function __construct(
        int $size = 10,
        ?Duration $minDuration = null,
    ) {
        if ($size < 1) {
            throw new \InvalidArgumentException('Window size must be greater than or equal to 1');
        }

        $this->size = $size;
        $this->minDurationMicros = max(0, ($minDuration ?? Duration::seconds(1))->toMicros());
    }
}
