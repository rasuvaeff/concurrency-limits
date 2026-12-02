<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests;

use Rasuvaeff\ConcurrencyLimits\LimitEstimate;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(LimitEstimate::class)]
final class LimitEstimateTest
{
    public function defaultsLeaveAlgorithmFieldsEmpty(): void
    {
        $estimate = new LimitEstimate(limit: 1.0);

        Assert::same($estimate->baselineRttMicros, 0);
        Assert::same($estimate->probeCount, 0);
        Assert::same($estimate->probeJitter, 1.0);
        Assert::same($estimate->longRttMicros, 0.0);
        Assert::same($estimate->longRttSamples, 0);
        Assert::same($estimate->longRttSumMicros, 0.0);
    }

    public function enforcedLimitTruncatesTheEstimate(): void
    {
        Assert::same((new LimitEstimate(limit: 20.99))->limit(), 20);
        Assert::same((new LimitEstimate(limit: 1.0))->limit(), 1);
    }

    #[DataProvider('invalidProvider')]
    public function rejectsEstimatesBelowOneOrNotFinite(float $limit): void
    {
        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('Limit estimate must be a finite number greater than or equal to 1');

        new LimitEstimate(limit: $limit);
    }

    public static function invalidProvider(): iterable
    {
        yield 'just below one' => [0.999];
        yield 'zero' => [0.0];
        yield 'not a number' => [NAN];
        yield 'infinite' => [INF];
    }
}
