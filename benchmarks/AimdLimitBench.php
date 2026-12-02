<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Benchmarks;

use Rasuvaeff\ConcurrencyLimits\AimdLimit;
use Rasuvaeff\ConcurrencyLimits\LimitEstimate;
use Rasuvaeff\ConcurrencyLimits\Sample;
use Rasuvaeff\Duration\Duration;
use Testo\Bench;

final class AimdLimitBench
{
    private static ?AimdLimit $aimd = null;

    #[Bench(
        callables: [
            'clamp only' => [self::class, 'clampOnly'],
        ],
        calls: 200_000,
        iterations: 10,
        // Overhead budget: one update (a Sample, the rule, a validated LimitEstimate)
        // within 20× of the bare clamp — ≈12× locally, about 1 µs absolute.
        tolerance: 19.0,
    )]
    public static function update(): int
    {
        self::$aimd ??= new AimdLimit(timeout: Duration::millis(100));

        return self::$aimd->update(estimate: new LimitEstimate(limit: 50.0), sample: new Sample(rttMicros: 20_000, inflight: 40))->limit();
    }

    public static function clampOnly(): int
    {
        return min(200, max(1, 51));
    }
}
