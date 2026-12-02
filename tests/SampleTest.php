<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests;

use Rasuvaeff\ConcurrencyLimits\Sample;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(Sample::class)]
final class SampleTest
{
    public function keepsItsValues(): void
    {
        $sample = new Sample(rttMicros: 0, inflight: 1, dropped: true);

        Assert::same($sample->rttMicros, 0);
        Assert::same($sample->inflight, 1);
        Assert::true($sample->dropped);
    }

    public function isNotDroppedByDefault(): void
    {
        Assert::false((new Sample(rttMicros: 5, inflight: 2))->dropped);
    }

    public function rejectsNegativeRoundTrip(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Round trip must be greater than or equal to 0');

        new Sample(rttMicros: -1, inflight: 1);
    }

    public function rejectsZeroInflight(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Inflight must be greater than or equal to 1');

        new Sample(rttMicros: 1, inflight: 0);
    }
}
