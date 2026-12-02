<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests;

use Rasuvaeff\ConcurrencyLimits\Sample;
use Rasuvaeff\ConcurrencyLimits\SampleWindow;
use Rasuvaeff\ConcurrencyLimits\WindowPolicy;
use Rasuvaeff\Duration\Duration;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(SampleWindow::class)]
final class SampleWindowTest
{
    public function startsEmpty(): void
    {
        $window = new SampleWindow();

        Assert::same($window->count, 0);
        Assert::same($window->rttSumMicros, 0);
        Assert::same($window->maxInflight, 0);
        Assert::false($window->dropped);
        Assert::null($window->startedAtMicros);
    }

    public function addAccumulatesAndKeepsFirstTimestamp(): void
    {
        $window = (new SampleWindow())
            ->add(new Sample(rttMicros: 100, inflight: 3), nowMicros: 10)
            ->add(new Sample(rttMicros: 300, inflight: 7, dropped: true), nowMicros: 20)
            ->add(new Sample(rttMicros: 200, inflight: 5), nowMicros: 30);

        Assert::same($window->count, 3);
        Assert::same($window->rttSumMicros, 600);
        Assert::same($window->maxInflight, 7);
        Assert::true($window->dropped);
        Assert::same($window->startedAtMicros, 10);
    }

    public function dropFlagIsStickyAndOffForCleanSamples(): void
    {
        $clean = (new SampleWindow())->add(new Sample(rttMicros: 1, inflight: 1), nowMicros: 0);
        $dropped = $clean->add(new Sample(rttMicros: 1, inflight: 1, dropped: true), nowMicros: 0);

        Assert::false($clean->dropped);
        Assert::true($dropped->dropped);
        Assert::true($dropped->add(new Sample(rttMicros: 1, inflight: 1), nowMicros: 0)->dropped);
    }

    public function aggregateAveragesRoundTripAndTakesPeakInflight(): void
    {
        $sample = (new SampleWindow())
            ->add(new Sample(rttMicros: 100, inflight: 3), nowMicros: 0)
            ->add(new Sample(rttMicros: 201, inflight: 9), nowMicros: 0)
            ->aggregate();

        Assert::same($sample->rttMicros, 150);
        Assert::same($sample->inflight, 9);
        Assert::false($sample->dropped);
    }

    public function aggregateOfSingleSampleKeepsItsInflight(): void
    {
        $sample = (new SampleWindow())->add(new Sample(rttMicros: 7, inflight: 1), nowMicros: 0)->aggregate();

        Assert::same($sample->inflight, 1);
        Assert::same($sample->rttMicros, 7);
    }

    public function aggregateOfEmptyWindowFails(): void
    {
        Expect::exception(\LogicException::class)->withMessage('Cannot aggregate an empty window');

        (new SampleWindow())->aggregate();
    }

    public function emptyWindowIsNeverReady(): void
    {
        Assert::false((new SampleWindow())->isReady(new WindowPolicy(size: 1, minDuration: Duration::zero()), nowMicros: 0));
    }

    public function readyNeedsBothCountAndDuration(): void
    {
        $policy = new WindowPolicy(size: 2, minDuration: Duration::micros(100));
        $one = (new SampleWindow())->add(new Sample(rttMicros: 1, inflight: 1), nowMicros: 1_000);
        $two = $one->add(new Sample(rttMicros: 1, inflight: 1), nowMicros: 1_000);

        Assert::false($one->isReady($policy, nowMicros: 5_000));
        Assert::false($two->isReady($policy, nowMicros: 1_099));
        Assert::true($two->isReady($policy, nowMicros: 1_100));
    }

    /**
     * @param non-empty-list<int<0, max>> $rtts
     * @param positive-int $inflight
     */
    #[Property(runs: 200)]
    public function aggregateStaysWithinSampleBounds(array $rtts, int $inflight): void
    {
        $window = new SampleWindow();
        foreach ($rtts as $i => $rtt) {
            $window = $window->add(new Sample(rttMicros: $rtt, inflight: $inflight + $i), nowMicros: $i);
        }

        $sample = $window->aggregate();

        Assert::true($sample->rttMicros >= min($rtts));
        Assert::true($sample->rttMicros <= max($rtts));
        Assert::same($sample->inflight, $inflight + count($rtts) - 1);
        Assert::same($window->count, count($rtts));
    }

    /** @return array<string, ArbitraryInterface> */
    public static function aggregateStaysWithinSampleBoundsGenerators(): array
    {
        return [
            'rtts' => Gen::nonEmptyArrayOf(Gen::intBetween(0, 10_000_000)),
            'inflight' => Gen::intBetween(1, 1_000),
        ];
    }
}
