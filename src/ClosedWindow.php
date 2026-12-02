<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

/**
 * A window claimed by one caller: its aggregate sample and the estimate it
 * must be applied to.
 *
 * @api
 */
final readonly class ClosedWindow
{
    public function __construct(
        public Sample $aggregate,
        public EstimateSnapshot $basis,
    ) {}
}
