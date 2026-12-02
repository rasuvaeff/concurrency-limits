<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

/**
 * Pure limit update rule: the next {@see LimitEstimate} from the current one and
 * a window's aggregated {@see Sample}. Implementations hold configuration only;
 * everything that changes lives in the estimate, so one instance serves every
 * worker and every limiter name.
 *
 * @api
 */
interface LimitAlgorithm
{
    public function initial(): LimitEstimate;

    /**
     * @return LimitEstimate whose {@see LimitEstimate::limit()} stays within the
     *                       algorithm's own [min, max] bounds
     */
    public function update(LimitEstimate $estimate, Sample $sample): LimitEstimate;
}
