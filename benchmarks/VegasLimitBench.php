<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Benchmarks;

use Rasuvaeff\ConcurrencyLimits\VegasLimit;
use Rasuvaeff\ConcurrencyLimits\LimitEstimate;
use Rasuvaeff\ConcurrencyLimits\Sample;
use Testo\Bench;

final class VegasLimitBench
{
    private static ?VegasLimit $algorithm = null;

    #[Bench(
        callables: [
            'aimd' => [AimdLimitBench::class, 'update'],
        ],
        calls: 200_000,
        iterations: 10,
        // Overhead budget against the cheapest algorithm: within 6× of an AIMD update
        // (≈4× locally: more arithmetic and a fuller estimate to build).
        tolerance: 5.0,
    )]
    public static function update(): float
    {
        self::$algorithm ??= new VegasLimit(jitter: static fn(): float => 0.75);

        return self::$algorithm->update(
            estimate: new LimitEstimate(limit: 50.0, baselineRttMicros: 10_000, probeJitter: 0.75, longRttMicros: 10_000.0, longRttSamples: 10, longRttSumMicros: 100_000.0),
            sample: new Sample(rttMicros: 12_000, inflight: 40),
        )->limit;
    }
}
