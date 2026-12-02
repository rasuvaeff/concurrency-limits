<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests\Internal;

use Rasuvaeff\ConcurrencyLimits\Internal\MonotonicClock;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(MonotonicClock::class)]
final class MonotonicClockTest
{
    public function readsHrtimeInMicroseconds(): void
    {
        $before = intdiv(hrtime(as_number: true), 1_000);
        $micros = MonotonicClock::micros();
        $after = intdiv(hrtime(as_number: true), 1_000);

        Assert::true($micros >= $before && $micros <= $after, "{$before} <= {$micros} <= {$after}");
    }
}
