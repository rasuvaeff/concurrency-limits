<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests;

use Rasuvaeff\ConcurrencyLimits\Gradient2Limit;
use Rasuvaeff\ConcurrencyLimits\Internal\LimitBounds;
use Rasuvaeff\ConcurrencyLimits\LimitEstimate;
use Rasuvaeff\ConcurrencyLimits\Sample;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(Gradient2Limit::class)]
#[Covers(LimitBounds::class)]
final class Gradient2LimitTest
{
    private const float FACTOR = 2.0 / 601.0;

    public function initialStartsAtTwentyWithEmptyAverage(): void
    {
        $estimate = (new Gradient2Limit())->initial();

        Assert::same($estimate->limit, 20.0);
        Assert::same($estimate->longRttSamples, 0);
    }

    public function warmUpIsPlainAverageAndSteadyLatencyGrowsByQueueSize(): void
    {
        $next = (new Gradient2Limit())->update(new LimitEstimate(limit: 20.0), new Sample(rttMicros: 1_000, inflight: 20));

        Assert::same($next->longRttSamples, 1);
        Assert::same($next->longRttSumMicros, 1_000.0);
        Assert::same($next->longRttMicros, 1_000.0);
        $this->near($next->limit, 20.8);
    }

    public function warmUpAveragesTheFirstTenWindows(): void
    {
        $gradient = new Gradient2Limit();
        $estimate = new LimitEstimate(limit: 20.0);

        foreach ([1_000, 3_000, 2_000] as $rtt) {
            $estimate = $gradient->update($estimate, new Sample(rttMicros: $rtt, inflight: 1));
        }

        Assert::same($estimate->longRttSamples, 3);
        Assert::same($estimate->longRttMicros, 2_000.0);
    }

    public function afterWarmUpTheAverageIsExponential(): void
    {
        $next = (new Gradient2Limit())->update($this->warmed(longRtt: 1_000.0), new Sample(rttMicros: 2_000, inflight: 1));

        Assert::same($next->longRttSamples, 10);
        $this->near($next->longRttMicros, 1_000.0 + 1_000.0 * self::FACTOR);
    }

    public function latencySpikeLowersTheLimit(): void
    {
        $next = (new Gradient2Limit())->update($this->warmed(longRtt: 1_000.0), new Sample(rttMicros: 3_000, inflight: 20));
        $long = 1_000.0 + 2_000.0 * self::FACTOR;
        $gradient = 1.5 * $long / 3_000.0;

        $this->near($next->limit, 20.0 * 0.8 + (20.0 * $gradient + 4.0) * 0.2);
        Assert::true($next->limit < 20.0);
    }

    public function gradientNeverCutsMoreThanHalf(): void
    {
        $next = (new Gradient2Limit(smoothing: 1.0, queueSize: 0))->update($this->warmed(longRtt: 1_000.0), new Sample(rttMicros: 100_000, inflight: 20));

        Assert::same($next->limit, 10.0);
    }

    public function longAverageFarAboveCurrentIsCutByFivePercent(): void
    {
        $next = (new Gradient2Limit())->update($this->warmed(longRtt: 3_000.0), new Sample(rttMicros: 1_000, inflight: 20));
        $long = 3_000.0 - 2_000.0 * self::FACTOR;

        $this->near($next->longRttMicros, $long * 0.95);
        $this->near($next->limit, 20.8);
    }

    public function longAverageExactlyTwiceCurrentIsNotCut(): void
    {
        $next = (new Gradient2Limit())->update(
            new LimitEstimate(limit: 20.0, longRttMicros: 0.0, longRttSamples: 1, longRttSumMicros: 3_000.0),
            new Sample(rttMicros: 1_500, inflight: 20),
        );

        Assert::same($next->longRttMicros, 2_250.0);

        $twice = (new Gradient2Limit())->update(
            new LimitEstimate(limit: 20.0, longRttSamples: 1, longRttSumMicros: 3_000.0),
            new Sample(rttMicros: 1_000, inflight: 20),
        );
        Assert::same($twice->longRttMicros, 2_000.0);
    }

    public function cutDuringWarmUpIsUndoneByTheNextWindow(): void
    {
        $next = (new Gradient2Limit())->update(
            new LimitEstimate(limit: 20.0, longRttMicros: 2_850.0, longRttSamples: 1, longRttSumMicros: 3_000.0),
            new Sample(rttMicros: 3_000, inflight: 20),
        );

        Assert::same($next->longRttMicros, 3_000.0);
        Assert::same($next->longRttSumMicros, 6_000.0);
    }

    public function zeroRoundTripCountsAsNoQueueing(): void
    {
        $next = (new Gradient2Limit())->update($this->warmed(longRtt: 1_000.0), new Sample(rttMicros: 0, inflight: 20));

        $this->near($next->limit, 20.8);
        $this->near($next->longRttMicros, 1_000.0 * (1.0 - self::FACTOR) * 0.95);
    }

    public function underHalfUsedKeepsLimitButStillLearnsLatency(): void
    {
        $next = (new Gradient2Limit())->update($this->warmed(longRtt: 1_000.0), new Sample(rttMicros: 3_000, inflight: 9));

        Assert::same($next->limit, 20.0);
        $this->near($next->longRttMicros, 1_000.0 + 2_000.0 * self::FACTOR);

        $half = (new Gradient2Limit())->update($this->warmed(longRtt: 1_000.0), new Sample(rttMicros: 1_000, inflight: 10));
        Assert::true($half->limit > 20.0);
    }

    public function clampsToConfiguredBounds(): void
    {
        $gradient = new Gradient2Limit(initialLimit: 20, minLimit: 19, maxLimit: 20, smoothing: 1.0);

        Assert::same($gradient->update($this->warmed(longRtt: 1_000.0), new Sample(rttMicros: 1_000, inflight: 20))->limit, 20.0);
        Assert::same($gradient->update($this->warmed(longRtt: 1_000.0), new Sample(rttMicros: 100_000, inflight: 20))->limit, 19.0);
    }

    /**
     * @param array{initialLimit?: int, minLimit?: int, maxLimit?: int, smoothing?: float, queueSize?: int, longWindow?: int, rttTolerance?: float} $arguments
     */
    #[DataProvider('invalidProvider')]
    public function rejectsInvalidConfiguration(array $arguments, string $message): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage($message);

        new Gradient2Limit(...$arguments);
    }

    public static function invalidProvider(): iterable
    {
        yield 'min above initial' => [['minLimit' => 21], 'Initial limit must be within [min limit, max limit]'];
        yield 'zero smoothing' => [['smoothing' => 0.0], 'Smoothing must be within (0, 1]'];
        yield 'smoothing above one' => [['smoothing' => 1.01], 'Smoothing must be within (0, 1]'];
        yield 'negative queue' => [['queueSize' => -1], 'Queue size must be greater than or equal to 0'];
        yield 'zero long window' => [['longWindow' => 0], 'Long window must be greater than or equal to 1'];
        yield 'tolerance below one' => [['rttTolerance' => 0.99], 'Round trip tolerance must be greater than or equal to 1'];
        yield 'infinite tolerance' => [['rttTolerance' => INF], 'Round trip tolerance must be greater than or equal to 1'];
    }

    public function acceptsBoundaryConfiguration(): void
    {
        $gradient = new Gradient2Limit(initialLimit: 1, minLimit: 1, maxLimit: 1, smoothing: 1.0, queueSize: 0, longWindow: 1, rttTolerance: 1.0);

        Assert::same($gradient->initial()->limit(), 1);
    }

    public function longWindowSetsTheAverageFactor(): void
    {
        $next = (new Gradient2Limit(longWindow: 1))->update($this->warmed(longRtt: 1_000.0), new Sample(rttMicros: 1_500, inflight: 1));

        Assert::same($next->longRttMicros, 1_500.0);
    }

    /**
     * @param int<0, max> $rtt
     * @param positive-int $inflight
     */
    #[Property(runs: 300)]
    public function limitStaysWithinBoundsAndIgnoresDrops(float $limit, float $longRtt, int $rtt, int $inflight): void
    {
        $gradient = new Gradient2Limit();
        $estimate = $this->warmed(longRtt: $longRtt, limit: $limit);

        $clean = $gradient->update($estimate, new Sample(rttMicros: $rtt, inflight: $inflight));
        $dropped = $gradient->update($estimate, new Sample(rttMicros: $rtt, inflight: $inflight, dropped: true));

        Assert::true($clean->limit >= 1.0 && $clean->limit <= 200.0);
        Assert::same($dropped->limit, $clean->limit);
        Assert::same($dropped->longRttMicros, $clean->longRttMicros);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function limitStaysWithinBoundsAndIgnoresDropsGenerators(): array
    {
        return [
            'limit' => Gen::floatBetween(1.0, 200.0),
            'longRtt' => Gen::floatBetween(0.0, 100_000.0),
            'rtt' => Gen::intBetween(0, 100_000),
            'inflight' => Gen::intBetween(1, 400),
        ];
    }

    private function warmed(float $longRtt, float $limit = 20.0): LimitEstimate
    {
        return new LimitEstimate(limit: $limit, longRttMicros: $longRtt, longRttSamples: 10, longRttSumMicros: 10.0 * $longRtt);
    }

    private function near(float $actual, float $expected): void
    {
        Assert::true(abs($actual - $expected) < 1e-9, sprintf('%.12f is not %.12f', $actual, $expected));
    }
}
