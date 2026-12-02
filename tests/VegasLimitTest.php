<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests;

use Rasuvaeff\ConcurrencyLimits\Internal\LimitBounds;
use Rasuvaeff\ConcurrencyLimits\LimitEstimate;
use Rasuvaeff\ConcurrencyLimits\Sample;
use Rasuvaeff\ConcurrencyLimits\VegasLimit;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(VegasLimit::class)]
#[Covers(LimitBounds::class)]
final class VegasLimitTest
{
    private const int BASELINE = 1_000;

    public function initialDrawsJitterAndStartsAtTwenty(): void
    {
        $estimate = $this->vegas()->initial();

        Assert::same($estimate->limit, 20.0);
        Assert::same($estimate->probeJitter, 0.75);
        Assert::same($estimate->baselineRttMicros, 0);
    }

    public function defaultJitterStaysWithinHalfToOne(): void
    {
        $vegas = new VegasLimit();

        for ($i = 0; $i < 200; ++$i) {
            $jitter = $vegas->initial()->probeJitter;
            Assert::true($jitter >= 0.5 && $jitter < 1.0);
        }
    }

    /**
     * Limit 100: step = log10root(100) = 2, so threshold 2, alpha 6, beta 12.
     */
    #[DataProvider('branchProvider')]
    public function followsNetflixBranches(int $rtt, int $inflight, bool $dropped, float $expected): void
    {
        $next = $this->vegas()->update(
            estimate: $this->warmed(100.0),
            sample: new Sample(rttMicros: $rtt, inflight: $inflight, dropped: $dropped),
        );

        Assert::same($next->limit, $expected);
        Assert::same($next->baselineRttMicros, self::BASELINE);
        Assert::same($next->probeCount, 1);
        Assert::same($next->probeJitter, 0.75);
    }

    public static function branchProvider(): iterable
    {
        yield 'no queue: aggressive growth by beta' => [1_000, 100, false, 112.0];
        yield 'queue at threshold still aggressive' => [1_020, 100, false, 112.0];
        yield 'small queue: grow by step' => [1_050, 100, false, 102.0];
        yield 'queue rounds up to alpha: hold' => [1_060, 100, false, 100.0];
        yield 'queue between alpha and beta: hold' => [1_100, 100, false, 100.0];
        yield 'queue of 12.3 rounds up past beta: shrink' => [1_140, 100, false, 98.0];
        yield 'queue exactly beta: hold' => [1_130, 100, false, 100.0];
        yield 'queue above beta: shrink by step' => [1_200, 100, false, 98.0];
        yield 'drop shrinks by step' => [1_000, 100, true, 98.0];
        yield 'drop shrinks even when idle' => [1_000, 10, true, 98.0];
        yield 'under half used: hold' => [1_000, 49, false, 100.0];
        yield 'exactly half used grows' => [1_000, 50, false, 112.0];
    }

    public function firstSampleOnlySetsBaseline(): void
    {
        $next = $this->vegas()->update(
            estimate: new LimitEstimate(limit: 20.0, probeJitter: 0.75),
            sample: new Sample(rttMicros: 5_000, inflight: 20, dropped: true),
        );

        Assert::same($next->limit, 20.0);
        Assert::same($next->baselineRttMicros, 5_000);
        Assert::same($next->probeCount, 1);
    }

    public function fasterSampleLowersBaselineWithoutChangingLimit(): void
    {
        $next = $this->vegas()->update(
            estimate: $this->warmed(100.0),
            sample: new Sample(rttMicros: self::BASELINE - 1, inflight: 100, dropped: true),
        );

        Assert::same($next->limit, 100.0);
        Assert::same($next->baselineRttMicros, self::BASELINE - 1);
    }

    public function zeroRoundTripLeavesEstimateUntouched(): void
    {
        $estimate = $this->warmed(100.0);

        Assert::same($this->vegas()->update($estimate, new Sample(rttMicros: 0, inflight: 100, dropped: true)), $estimate);
    }

    public function probeResetsBaselineAfterJitterTimesMultiplierTimesLimitWindows(): void
    {
        $jitters = [0.6];
        $vegas = new VegasLimit(jitter: static function () use (&$jitters): float {
            return array_shift($jitters) ?? 0.9;
        });
        $due = new LimitEstimate(limit: 100.0, baselineRttMicros: self::BASELINE, probeCount: 2_249, probeJitter: 0.75);

        $probed = $vegas->update($due, new Sample(rttMicros: 3_000, inflight: 100));

        Assert::same($probed->limit, 100.0);
        Assert::same($probed->baselineRttMicros, 3_000);
        Assert::same($probed->probeCount, 0);
        Assert::same($probed->probeJitter, 0.6);

        $notYet = new LimitEstimate(limit: 100.0, baselineRttMicros: self::BASELINE, probeCount: 2_248, probeJitter: 0.75);
        Assert::same($vegas->update($notYet, new Sample(rttMicros: 3_000, inflight: 100))->probeCount, 2_249);
    }

    public function smoothingBlendsOldAndNewLimit(): void
    {
        $vegas = new VegasLimit(smoothing: 0.5, jitter: static fn(): float => 0.75);

        $next = $vegas->update($this->warmed(100.0), new Sample(rttMicros: self::BASELINE, inflight: 100));

        Assert::same($next->limit, 106.0);
    }

    public function clampsToConfiguredBounds(): void
    {
        $vegas = new VegasLimit(initialLimit: 10, minLimit: 5, maxLimit: 110, jitter: static fn(): float => 0.75);

        Assert::same($vegas->update($this->warmed(100.0), new Sample(rttMicros: self::BASELINE, inflight: 100))->limit, 110.0);
        Assert::same($vegas->update($this->warmed(5.0), new Sample(rttMicros: self::BASELINE, inflight: 5, dropped: true))->limit, 5.0);
    }

    public function stepIsOneBelowTen(): void
    {
        $next = $this->vegas()->update($this->warmed(9.0), new Sample(rttMicros: self::BASELINE, inflight: 9, dropped: true));

        Assert::same($next->limit, 8.0);
    }

    public function stepGrowsWithLogOfLimit(): void
    {
        $next = $this->vegas()->update($this->warmed(1_000.0), new Sample(rttMicros: self::BASELINE, inflight: 1_000, dropped: true));

        Assert::same($next->limit, 997.0);
    }

    /**
     * @param array{initialLimit?: int, minLimit?: int, maxLimit?: int, smoothing?: float, probeMultiplier?: int} $arguments
     */
    #[DataProvider('invalidProvider')]
    public function rejectsInvalidConfiguration(array $arguments, string $message): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage($message);

        new VegasLimit(...$arguments);
    }

    public static function invalidProvider(): iterable
    {
        yield 'max below initial' => [['maxLimit' => 10], 'Initial limit must be within [min limit, max limit]'];
        yield 'zero smoothing' => [['smoothing' => 0.0], 'Smoothing must be within (0, 1]'];
        yield 'smoothing above one' => [['smoothing' => 1.01], 'Smoothing must be within (0, 1]'];
        yield 'zero probe multiplier' => [['probeMultiplier' => 0], 'Probe multiplier must be greater than or equal to 1'];
    }

    public function acceptsBoundaryConfiguration(): void
    {
        $vegas = new VegasLimit(initialLimit: 1, minLimit: 1, maxLimit: 1, smoothing: 1.0, probeMultiplier: 1, jitter: static fn(): float => 0.5);

        Assert::same($vegas->initial()->limit(), 1);
    }

    /**
     * @param positive-int $rtt
     * @param positive-int $inflight
     */
    #[Property(runs: 300)]
    public function limitStaysWithinBoundsAndDropsNeverRaiseIt(float $limit, int $rtt, int $inflight, bool $dropped, int $probeCount): void
    {
        $estimate = new LimitEstimate(limit: $limit, baselineRttMicros: self::BASELINE, probeCount: $probeCount, probeJitter: 0.75);
        $next = $this->vegas()->update($estimate, new Sample(rttMicros: $rtt, inflight: $inflight, dropped: $dropped));

        Assert::true($next->limit >= 1.0 && $next->limit <= 1_000.0);
        if ($dropped) {
            Assert::true($next->limit <= $limit);
        }
    }

    /** @return array<string, ArbitraryInterface> */
    public static function limitStaysWithinBoundsAndDropsNeverRaiseItGenerators(): array
    {
        return [
            'limit' => Gen::floatBetween(1.0, 1_000.0),
            'rtt' => Gen::intBetween(1, 10 * self::BASELINE),
            'inflight' => Gen::intBetween(1, 1_500),
            'dropped' => Gen::bool(),
            'probeCount' => Gen::intBetween(0, 40_000),
        ];
    }

    private function vegas(): VegasLimit
    {
        return new VegasLimit(jitter: static fn(): float => 0.75);
    }

    private function warmed(float $limit): LimitEstimate
    {
        return new LimitEstimate(limit: $limit, baselineRttMicros: self::BASELINE, probeJitter: 0.75);
    }
}
