<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Benchmarks;

use Rasuvaeff\ConcurrencyLimits\AimdLimit;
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
        // Overhead budget: one update (a Sample plus the rule) within 6× of the bare clamp.
        tolerance: 5.0,
    )]
    public static function update(): int
    {
        self::$aimd ??= new AimdLimit(timeout: Duration::millis(100));

        return self::$aimd->update(limit: 50, sample: new Sample(rttMicros: 20_000, inflight: 40));
    }

    public static function clampOnly(): int
    {
        return min(200, max(1, 51));
    }
}
