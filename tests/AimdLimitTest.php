<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests;

use Rasuvaeff\ConcurrencyLimits\AimdLimit;
use Rasuvaeff\ConcurrencyLimits\Internal\LimitBounds;
use Rasuvaeff\ConcurrencyLimits\LimitEstimate;
use Rasuvaeff\ConcurrencyLimits\Sample;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\SampleGenerators;
use Rasuvaeff\Duration\Duration;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(AimdLimit::class)]
#[Covers(LimitBounds::class)]
final class AimdLimitTest
{
    private const int TIMEOUT_MICROS = 100_000;

    public function initialEstimateDefaultsToTwenty(): void
    {
        Assert::same($this->aimd()->initial()->limit(), 20);
    }

    /**
     * @param positive-int $limit
     * @param positive-int $expected
     */
    #[DataProvider('updateProvider')]
    public function updateFollowsNetflixRule(int $limit, Sample $sample, int $expected): void
    {
        Assert::same($this->aimd()->update(estimate: new LimitEstimate(limit: (float) $limit), sample: $sample)->limit(), $expected);
    }

    public static function updateProvider(): iterable
    {
        yield 'drop cuts by ratio and truncates' => [9, new Sample(rttMicros: 1, inflight: 9, dropped: true), 8];
        yield 'drop at 2 truncates to 1' => [2, new Sample(rttMicros: 1, inflight: 2, dropped: true), 1];
        yield 'drop at min stays at min' => [1, new Sample(rttMicros: 1, inflight: 1, dropped: true), 1];
        yield 'round trip over timeout counts as drop' => [20, new Sample(rttMicros: self::TIMEOUT_MICROS + 1, inflight: 20), 18];
        yield 'round trip equal to timeout is not a drop' => [20, new Sample(rttMicros: self::TIMEOUT_MICROS, inflight: 20), 21];
        yield 'half used grows by one' => [20, new Sample(rttMicros: 1, inflight: 10), 21];
        yield 'less than half used stays' => [20, new Sample(rttMicros: 1, inflight: 9), 20];
        yield 'growth clamped to max' => [200, new Sample(rttMicros: 1, inflight: 200), 200];
        yield 'limit above max is clamped down' => [250, new Sample(rttMicros: 1, inflight: 1), 200];
    }

    public function customBoundsAndRatioApply(): void
    {
        $aimd = new AimdLimit(
            timeout: Duration::millis(10),
            initialLimit: 5,
            minLimit: 4,
            maxLimit: 6,
            backoffRatio: 0.5,
        );

        Assert::same($aimd->initial()->limit(), 5);
        Assert::same($aimd->update(estimate: new LimitEstimate(limit: 6.0), sample: new Sample(rttMicros: 1, inflight: 6, dropped: true))->limit(), 4);
        Assert::same($aimd->update(estimate: new LimitEstimate(limit: 6.0), sample: new Sample(rttMicros: 1, inflight: 6))->limit(), 6);
    }

    public function acceptsBoundaryConfiguration(): void
    {
        $aimd = new AimdLimit(timeout: Duration::micros(1), initialLimit: 1, minLimit: 1, maxLimit: 1, backoffRatio: 0.5);

        Assert::same($aimd->initial()->limit(), 1);
    }

    /**
     * @param array{timeout?: Duration, initialLimit?: int, minLimit?: int, maxLimit?: int, backoffRatio?: float} $arguments
     */
    #[DataProvider('invalidProvider')]
    public function rejectsInvalidConfiguration(array $arguments, string $message): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage($message);

        new AimdLimit(...[...['timeout' => Duration::seconds(1)], ...$arguments]);
    }

    public static function invalidProvider(): iterable
    {
        yield 'min below 1' => [['minLimit' => 0, 'initialLimit' => 1], 'Min limit must be greater than or equal to 1'];
        yield 'max below min' => [['minLimit' => 5, 'maxLimit' => 4, 'initialLimit' => 5], 'Max limit must be greater than or equal to min limit'];
        yield 'initial below min' => [['minLimit' => 5, 'initialLimit' => 4], 'Initial limit must be within [min limit, max limit]'];
        yield 'initial above max' => [['maxLimit' => 10, 'initialLimit' => 11], 'Initial limit must be within [min limit, max limit]'];
        yield 'ratio below 0.5' => [['backoffRatio' => 0.49], 'Backoff ratio must be within [0.5, 1)'];
        yield 'ratio of 1' => [['backoffRatio' => 1.0], 'Backoff ratio must be within [0.5, 1)'];
        yield 'zero timeout' => [['timeout' => Duration::zero()], 'Timeout must be greater than zero'];
    }

    /**
     * @param positive-int $limit
     */
    #[Property(runs: 300)]
    public function limitStaysWithinBounds(int $limit, Sample $sample): void
    {
        $next = $this->aimd()->update(estimate: new LimitEstimate(limit: (float) $limit), sample: $sample)->limit();

        Assert::true($next >= 1);
        Assert::true($next <= 200);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function limitStaysWithinBoundsGenerators(): array
    {
        return [
            'limit' => Gen::intBetween(1, 1_000),
            'sample' => SampleGenerators::samples(self::TIMEOUT_MICROS),
        ];
    }

    /**
     * Inflight is built as a percentage of the limit (1..200%), so the idle
     * branch (under half used) is constructed rather than left to chance.
     *
     * @param positive-int $limit
     * @param int<1, 200> $inflightPercent
     * @param int<0, max> $rttMicros
     */
    #[Property(runs: 300)]
    public function overloadNeverRaisesAndHealthySaturationNeverLowers(
        int $limit,
        int $inflightPercent,
        int $rttMicros,
        bool $dropped,
    ): void {
        $sample = new Sample(
            rttMicros: $rttMicros,
            inflight: max(1, intdiv($limit * $inflightPercent, 100)),
            dropped: $dropped,
        );
        $next = $this->aimd()->update(estimate: new LimitEstimate(limit: (float) $limit), sample: $sample)->limit();
        $overload = $dropped || $rttMicros > self::TIMEOUT_MICROS;
        $saturated = $sample->inflight * 2 >= $limit;

        Classify::cover($overload, 'overload', 10.0);
        Classify::cover(!$overload && $saturated, 'saturated', 10.0);
        Classify::cover(!$overload && !$saturated, 'idle', 5.0);

        if ($overload) {
            Assert::true($next < $limit || $limit === 1);
        } elseif ($saturated) {
            Assert::same($next, $limit + 1);
        } else {
            Assert::same($next, $limit);
        }
    }

    /** @return array<string, ArbitraryInterface> */
    public static function overloadNeverRaisesAndHealthySaturationNeverLowersGenerators(): array
    {
        return [
            'limit' => Gen::intBetween(1, 199),
            'inflightPercent' => Gen::intBetween(1, 200),
            'rttMicros' => Gen::intBetween(0, intdiv(3 * self::TIMEOUT_MICROS, 2)),
            'dropped' => Gen::frequency([[1, Gen::constant(value: true)], [3, Gen::constant(value: false)]]),
        ];
    }

    /** @return iterable<string, array{int, int, int, bool}> */
    public static function overloadNeverRaisesAndHealthySaturationNeverLowersExamples(): iterable
    {
        yield 'drop at the floor' => [1, 100, 1, true];
        yield 'exactly half used' => [10, 50, 1, false];
        yield 'one below half' => [11, 45, 1, false];
        yield 'just over timeout' => [10, 100, self::TIMEOUT_MICROS + 1, false];
        yield 'exactly at timeout is healthy' => [10, 100, self::TIMEOUT_MICROS, false];
    }

    private function aimd(): AimdLimit
    {
        return new AimdLimit(timeout: Duration::micros(self::TIMEOUT_MICROS));
    }
}
