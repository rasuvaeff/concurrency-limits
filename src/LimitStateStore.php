<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

/**
 * Where the limit and its sample window live between calls. Shared-nothing
 * PHP keeps nothing between requests, so a cross-process store is what makes
 * the limit adaptive at all.
 *
 * @api
 */
interface LimitStateStore
{
    /**
     * @param non-empty-string $name
     */
    public function get(string $name): ?LimitState;

    /**
     * Atomically replace the state of $name with what $mutator returns for the
     * current one (null when none is stored yet).
     *
     * @param non-empty-string $name
     * @param \Closure(?LimitState): LimitState $mutator
     */
    public function update(string $name, \Closure $mutator): LimitState;
}
