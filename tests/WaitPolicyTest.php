<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests;

use Rasuvaeff\ConcurrencyLimits\WaitPolicy;
use Rasuvaeff\Duration\Duration;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(WaitPolicy::class)]
final class WaitPolicyTest
{
    public function hasDefaults(): void
    {
        $policy = new WaitPolicy(maxWait: Duration::millis(200));

        Assert::same($policy->maxWait->toMillis(), 200);
        Assert::same($policy->pollInterval->toMillis(), 50);
        Assert::same($policy->pollJitter, 0.5);
    }

    public function pauseWithoutJitterIsThePollInterval(): void
    {
        $policy = new WaitPolicy(maxWait: Duration::seconds(1), pollInterval: Duration::micros(700), pollJitter: 0.0);

        Assert::same($policy->pause(Duration::seconds(1))->toMicros(), 700);
        Assert::same($policy->pause(Duration::micros(300))->toMicros(), 300);
    }

    #[Property(runs: 300)]
    public function pauseStaysWithinTheJitterAndTheRemainingWait(int $interval, int $jitterPercent, int $remaining): void
    {
        $policy = new WaitPolicy(maxWait: Duration::seconds(1), pollInterval: Duration::micros($interval), pollJitter: $jitterPercent / 100);
        $pause = $policy->pause(Duration::micros($remaining))->toMicros();
        $delta = (int) ($interval * ($jitterPercent / 100));

        Assert::true($pause >= min($remaining, max(1, $interval - $delta)), "pause {$pause}");
        Assert::true($pause <= min($remaining, $interval + $delta), "pause {$pause}");
    }

    /** @return array<string, ArbitraryInterface> */
    public static function pauseStaysWithinTheJitterAndTheRemainingWaitGenerators(): array
    {
        return [
            'interval' => Gen::intBetween(1, 100_000),
            'jitterPercent' => Gen::intBetween(0, 100),
            'remaining' => Gen::intBetween(1, 200_000),
        ];
    }

    public function jitterReachesBothSidesOfTheInterval(): void
    {
        $policy = new WaitPolicy(maxWait: Duration::seconds(1), pollInterval: Duration::micros(1_000), pollJitter: 0.5);
        $pauses = [];
        for ($i = 0; $i < 200; ++$i) {
            $pauses[] = $policy->pause(Duration::seconds(1))->toMicros();
        }

        Assert::true(min($pauses) < 900);
        Assert::true(max($pauses) > 1_100);
    }

    public function rejectsZeroMaxWait(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Max wait must be greater than zero');

        new WaitPolicy(maxWait: Duration::zero());
    }

    public function rejectsZeroPollInterval(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Poll interval must be greater than zero');

        new WaitPolicy(maxWait: Duration::seconds(1), pollInterval: Duration::zero());
    }

    #[DataProvider('invalidJitterProvider')]
    public function rejectsJitterOutsideZeroToOne(float $jitter): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Poll jitter must be between 0 and 1');

        new WaitPolicy(maxWait: Duration::seconds(1), pollJitter: $jitter);
    }

    public static function invalidJitterProvider(): iterable
    {
        yield 'negative' => [-0.01];
        yield 'above one' => [1.01];
        yield 'not a number' => [\NAN];
    }

    public function acceptsFullJitter(): void
    {
        Assert::same((new WaitPolicy(maxWait: Duration::seconds(1), pollJitter: 1.0))->pollJitter, 1.0);
    }
}
