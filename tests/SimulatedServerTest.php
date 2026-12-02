<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests;

use Rasuvaeff\ConcurrencyLimits\AimdLimit;
use Rasuvaeff\ConcurrencyLimits\Gradient2Limit;
use Rasuvaeff\ConcurrencyLimits\LimitEstimate;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\ServerSimulator;
use Rasuvaeff\ConcurrencyLimits\VegasLimit;
use Rasuvaeff\Duration\Duration;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

/**
 * Closed-loop behaviour against {@see ServerSimulator}: demand ten times the
 * capacity, timeout twice the base latency. Bounds were calibrated with a margin
 * over random servers (capacity 2..300, latency 0.5..50 ms): AIMD settled in
 * [1.74C, 2C+1] over 400; Vegas in [1.02C, C+26] over 1500 with jitter forced to
 * its ends half the time (0.5 probes most often and overshot C+24 once, 2026-12-02).
 */
#[Test]
#[Covers(AimdLimit::class)]
#[Covers(VegasLimit::class)]
#[Covers(Gradient2Limit::class)]
final class SimulatedServerTest
{
    private const int WINDOWS = 600;

    /**
     * AIMD backs off at the timeout: base × limit / C > 2 × base, i.e. above 2C.
     *
     * @param positive-int $capacity
     * @param positive-int $latency
     */
    #[Property(runs: 40)]
    public function aimdSettlesAtTheTimeoutShedsAndRecovers(int $capacity, int $latency): void
    {
        $server = new ServerSimulator(capacity: $capacity, baseLatencyMicros: $latency, timeoutMicros: 2 * $latency);
        $aimd = new AimdLimit(timeout: Duration::micros(2 * $latency), maxLimit: 2_000);

        $this->assertPhases(
            server: $server,
            algorithm: $aimd,
            start: $aimd->initial(),
            low: static fn(int $c): float => 1.5 * $c - 1.0,
            high: static fn(int $c): float => 2.0 * $c + 1.0,
        );
    }

    /**
     * Vegas holds the queue between 3 and 6 × log10root(limit): close to C.
     *
     * @param positive-int $capacity
     * @param positive-int $latency
     */
    #[Property(runs: 40)]
    public function vegasSettlesNearCapacityShedsAndRecovers(int $capacity, int $latency, float $jitter): void
    {
        $server = new ServerSimulator(capacity: $capacity, baseLatencyMicros: $latency, timeoutMicros: 2 * $latency);
        $vegas = new VegasLimit(maxLimit: 2_000, jitter: static fn(): float => $jitter);

        $this->assertPhases(
            server: $server,
            algorithm: $vegas,
            start: $vegas->initial(),
            low: static fn(int $c): float => 0.9 * $c,
            high: static fn(int $c): float => $c + 36.0,
        );
    }

    /** @return array<string, ArbitraryInterface> */
    public static function aimdSettlesAtTheTimeoutShedsAndRecoversGenerators(): array
    {
        return [
            'capacity' => Gen::intBetween(2, 300),
            'latency' => Gen::intBetween(500, 50_000),
        ];
    }

    /** @return array<string, ArbitraryInterface> */
    public static function vegasSettlesNearCapacityShedsAndRecoversGenerators(): array
    {
        return [
            'capacity' => Gen::intBetween(2, 300),
            'latency' => Gen::intBetween(500, 50_000),
            'jitter' => Gen::floatBetween(0.5, 0.999),
        ];
    }

    /** @return iterable<string, array{int, int, float}> */
    public static function vegasSettlesNearCapacityShedsAndRecoversExamples(): iterable
    {
        yield 'overshot C+24 at jitter 0.5' => [38, 500, 0.5];
        yield 'smallest server, slowest probes' => [2, 50_000, 0.999];
    }

    /**
     * Gradient2 follows changes in latency, not capacity: steady queueing
     * becomes its new normal, so it is checked for reacting, not converging.
     */
    public function gradient2ShrinksWhenLatencyJumpsAndGrowsBackWhenItReturns(): void
    {
        $gradient = new Gradient2Limit(maxLimit: 2_000);
        $calm = new ServerSimulator(capacity: 1_000, baseLatencyMicros: 10_000, timeoutMicros: 1_000_000);
        [$steady] = $calm->run($gradient, new LimitEstimate(limit: 100.0), demand: 100, windows: 100);

        $slow = new ServerSimulator(capacity: 25, baseLatencyMicros: 10_000, timeoutMicros: 1_000_000);
        [$shed, $shedding] = $slow->run($gradient, $steady, demand: 100, windows: 20);

        $before = $steady->limit();
        Assert::true($shedding[0] < $before);
        Assert::true($shed->limit() < 0.8 * $before);

        [, $recovering] = $calm->run($gradient, $shed, demand: 10_000, windows: 100);
        Assert::true($recovering[99] > $shed->limit());
    }

    public function gradient2DoesNotGrowWhileDemandStaysUnderHalf(): void
    {
        $gradient = new Gradient2Limit(maxLimit: 2_000);
        $calm = new ServerSimulator(capacity: 1_000, baseLatencyMicros: 10_000, timeoutMicros: 1_000_000);

        [$estimate] = $calm->run($gradient, new LimitEstimate(limit: 100.0), demand: 49, windows: 200);

        Assert::same($estimate->limit, 100.0);
    }

    /**
     * Three phases of WINDOWS each: full capacity, half capacity, full again.
     * The tail (last 100 windows) of each must sit within [low, high] of the
     * capacity of that phase.
     *
     * @param \Closure(int): float $low
     * @param \Closure(int): float $high
     */
    private function assertPhases(
        ServerSimulator $server,
        \Rasuvaeff\ConcurrencyLimits\LimitAlgorithm $algorithm,
        LimitEstimate $start,
        \Closure $low,
        \Closure $high,
    ): void {
        $capacity = $server->capacity;
        $half = max(1, intdiv($capacity, 2));
        $demand = 10 * $capacity;

        [$settled, $first] = $server->run($algorithm, $start, demand: $demand, windows: self::WINDOWS);
        [$shed, $second] = $server->withCapacity($half)->run($algorithm, $settled, demand: $demand, windows: self::WINDOWS);
        [, $third] = $server->run($algorithm, $shed, demand: $demand, windows: self::WINDOWS);

        foreach ([[$first, $capacity], [$second, $half], [$third, $capacity]] as [$trajectory, $c]) {
            $tail = array_slice($trajectory, -100);
            Assert::true(min($tail) >= $low($c), sprintf('tail min %d below %.1f for capacity %d', min($tail), $low($c), $c));
            Assert::true(max($tail) <= $high($c), sprintf('tail max %d above %.1f for capacity %d', max($tail), $high($c), $c));
        }
    }
}
