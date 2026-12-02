<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

use Rasuvaeff\Duration\Duration;

/**
 * Slots, the sample window and the limit estimate of every limiter name, kept
 * together so that one atomic step admits a call and another releases it and
 * records its sample.
 *
 * The store owns window time: a window opens and closes on the store's clock
 * (Redis `TIME`, `hrtime()` for single-host stores), never on the caller's.
 *
 * @api
 */
interface AdaptiveStore
{
    /**
     * Admits the call if live slots are below the enforced limit. A name the
     * store has never seen is enforced at $initialLimit.
     *
     * @param positive-int $initialLimit
     */
    public function acquire(string $name, int $initialLimit, Duration $lease): Admission;

    /**
     * Frees the slot and, given a sample, adds it to the window. The caller whose
     * sample closes the window gets it back — already reset in the store, so no
     * other caller sees the same window.
     */
    public function release(string $name, string $token, ?Sample $sample, WindowPolicy $policy): ?ClosedWindow;

    /**
     * Stores $estimate if the version is still $expectedVersion and bumps the
     * version. Returns null on success, or the current snapshot when another
     * caller published first.
     *
     * @param int<0, max> $expectedVersion
     */
    public function publish(string $name, int $expectedVersion, LimitEstimate $estimate): ?EstimateSnapshot;

    /**
     * @param positive-int $initialLimit
     *
     * @return positive-int
     */
    public function limit(string $name, int $initialLimit): int;

    /**
     * @return int<0, max>
     */
    public function activeCount(string $name): int;
}
