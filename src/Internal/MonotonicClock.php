<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Internal;

/**
 * The default clock: `hrtime()` in microseconds — monotonic and shared by every
 * process of a host, so APCu workers can compare its readings.
 *
 * @internal
 */
final class MonotonicClock
{
    public static function micros(): int
    {
        return intdiv(hrtime(as_number: true), 1_000);
    }
}
