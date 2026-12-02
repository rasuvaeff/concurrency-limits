<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

/**
 * A stored estimate and its version. `estimate` is null until the first publish:
 * the algorithm's initial estimate applies.
 *
 * @api
 */
final readonly class EstimateSnapshot
{
    /**
     * @param int<0, max> $version
     */
    public function __construct(
        public ?LimitEstimate $estimate,
        public int $version,
    ) {}
}
