<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Benchmarks;

use Rasuvaeff\Bulkhead\InMemoryBulkheadStore;
use Rasuvaeff\Bulkhead\SharedBulkhead;
use Rasuvaeff\ConcurrencyLimits\AdaptiveBulkhead;
use Rasuvaeff\ConcurrencyLimits\AimdLimit;
use Rasuvaeff\ConcurrencyLimits\InMemoryAdaptiveStore;
use Rasuvaeff\Duration\Duration;
use Testo\Bench;

final class AdaptiveBulkheadBench
{
    private static ?AdaptiveBulkhead $adaptive = null;
    private static ?SharedBulkhead $static = null;

    #[Bench(
        callables: [
            'static bulkhead' => [self::class, 'staticCall'],
        ],
        calls: 100_000,
        iterations: 10,
        // Overhead budget, not a race: adaptive rebuilds the immutable store record
        // and window and builds a Sample per call (≈3.2× locally, ~3 µs absolute
        // since the AdaptiveStore rework), and must stay within 4× of a static bulkhead.
        tolerance: 3.0,
    )]
    public static function adaptiveCall(): int
    {
        self::$adaptive ??= new AdaptiveBulkhead(
            name: 'bench',
            algorithm: new AimdLimit(timeout: Duration::seconds(1), maxLimit: 1_000),
            store: new InMemoryAdaptiveStore(),
            lease: Duration::seconds(60),
        );

        return self::$adaptive->call(static fn(): int => 42);
    }

    public static function staticCall(): int
    {
        self::$static ??= new SharedBulkhead(
            name: 'bench',
            maxConcurrent: 1_000,
            store: new InMemoryBulkheadStore(),
            lease: Duration::seconds(60),
            maxWait: Duration::zero(),
        );

        return self::$static->call(static fn(): int => 42);
    }
}
