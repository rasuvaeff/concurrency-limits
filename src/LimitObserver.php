<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

/**
 * Told whenever a published estimate changes the enforced limit — for metrics
 * and logs, without a hard dependency on either.
 *
 * @api
 */
interface LimitObserver
{
    /**
     * @param positive-int $previous
     * @param positive-int $current
     */
    public function limitChanged(string $name, int $previous, int $current): void;
}
