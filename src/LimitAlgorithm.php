<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

/**
 * Pure limit update rule: the next concurrency limit from the current one and
 * a window's aggregated {@see Sample}. Implementations hold configuration only,
 * never state, so one instance serves every worker and every limiter name.
 *
 * @api
 */
interface LimitAlgorithm
{
    /**
     * @return positive-int
     */
    public function initialLimit(): int;

    /**
     * @param positive-int $limit
     *
     * @return positive-int a value within the algorithm's own [min, max] bounds
     */
    public function update(int $limit, Sample $sample): int;
}
