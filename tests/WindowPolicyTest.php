<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests;

use Rasuvaeff\ConcurrencyLimits\WindowPolicy;
use Rasuvaeff\Duration\Duration;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(WindowPolicy::class)]
final class WindowPolicyTest
{
    public function defaultsFollowNetflix(): void
    {
        $policy = new WindowPolicy();

        Assert::same($policy->size, 10);
        Assert::same($policy->minDurationMicros, 1_000_000);
    }

    public function acceptsSmallestValues(): void
    {
        $policy = new WindowPolicy(size: 1, minDuration: Duration::zero());

        Assert::same($policy->size, 1);
        Assert::same($policy->minDurationMicros, 0);
    }

    public function rejectsZeroSize(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Window size must be greater than or equal to 1');

        new WindowPolicy(size: 0);
    }
}
