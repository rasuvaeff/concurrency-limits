<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Benchmarks;

use Rasuvaeff\Bulkhead\InMemoryBulkheadStore;
use Rasuvaeff\Bulkhead\SharedBulkhead;
use Rasuvaeff\ConcurrencyLimits\AdaptiveBulkhead;
use Rasuvaeff\ConcurrencyLimits\AimdLimit;
use Rasuvaeff\ConcurrencyLimits\InMemoryLimitStateStore;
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
        // Overhead budget, not a race: adaptive pays a state read and a sample
        // write per call (≈2× locally), and must stay within 3× of a static bulkhead.
        tolerance: 2.0,
    )]
    public static function adaptiveCall(): int
    {
        self::$adaptive ??= new AdaptiveBulkhead(
            name: 'bench',
            algorithm: new AimdLimit(timeout: Duration::seconds(1), maxLimit: 1_000),
            slots: new InMemoryBulkheadStore(),
            states: new InMemoryLimitStateStore(),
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
