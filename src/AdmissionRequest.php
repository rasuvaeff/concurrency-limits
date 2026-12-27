<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

use Rasuvaeff\Duration\Duration;

/**
 * What a caller asks of {@see AdaptiveStore::acquire()}.
 *
 * A field added later always defaults to the behaviour before it, so a store
 * that does not know it keeps working.
 *
 * @api
 */
final readonly class AdmissionRequest
{
    /** @var positive-int */
    public int $initialLimit;
    /** @var int<1, 100> */
    public int $sharePercent;

    /**
     * @param int $initialLimit limit enforced for a name the store has never seen, ≥ 1
     * @param Duration $lease TTL of the slot, > 0
     * @param int $sharePercent part of the enforced limit this call may fill, 1..100
     */
    public function __construct(
        int $initialLimit,
        public Duration $lease,
        int $sharePercent = 100,
    ) {
        if ($initialLimit < 1) {
            throw new \InvalidArgumentException('Initial limit must be greater than or equal to 1');
        }
        if (!$lease->isPositive()) {
            throw new \InvalidArgumentException('Lease must be greater than zero');
        }
        if ($sharePercent < 1 || $sharePercent > 100) {
            throw new \InvalidArgumentException('Share percent must be between 1 and 100');
        }

        $this->initialLimit = $initialLimit;
        $this->sharePercent = $sharePercent;
    }

    /**
     * Live slots at which this call is rejected: its share of $limit rounded
     * down, but at least 1 — with a limit of 1 every share is equal.
     *
     * @param positive-int $limit
     *
     * @return positive-int
     */
    public function allowed(int $limit): int
    {
        // Split so that a limit near PHP_INT_MAX does not overflow into a float.
        return max(1, intdiv($limit, 100) * $this->sharePercent + intdiv($limit % 100 * $this->sharePercent, 100));
    }
}
