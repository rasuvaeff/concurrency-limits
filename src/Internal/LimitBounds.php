<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Internal;

/**
 * The validated [min, max] range of an algorithm and its starting point.
 *
 * @internal
 */
final readonly class LimitBounds
{
    /** @var positive-int */
    public int $initial;
    /** @var positive-int */
    public int $min;
    /** @var positive-int */
    public int $max;

    public function __construct(int $initial, int $min, int $max)
    {
        if ($min < 1) {
            throw new \InvalidArgumentException('Min limit must be greater than or equal to 1');
        }

        if ($max < $min) {
            throw new \InvalidArgumentException('Max limit must be greater than or equal to min limit');
        }

        if ($initial < $min || $initial > $max) {
            throw new \InvalidArgumentException('Initial limit must be within [min limit, max limit]');
        }

        $this->min = $min;
        $this->initial = max($initial, $min);
        $this->max = max($max, $min);
    }

    public function clamp(float $limit): float
    {
        return min((float) $this->max, max((float) $this->min, $limit));
    }
}
