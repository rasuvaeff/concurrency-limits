<?php

declare(strict_types=1);

use Rasuvaeff\Bulkhead\BulkheadFullException;
use Rasuvaeff\Bulkhead\InMemoryBulkheadStore;
use Rasuvaeff\ConcurrencyLimits\AdaptiveBulkhead;
use Rasuvaeff\ConcurrencyLimits\AimdLimit;
use Rasuvaeff\ConcurrencyLimits\InMemoryLimitStateStore;
use Rasuvaeff\ConcurrencyLimits\WindowPolicy;
use Rasuvaeff\Duration\Duration;

require __DIR__ . '/../vendor/autoload.php';

// A simulated clock keeps the demo instant and deterministic: each "request"
// advances it by its latency instead of sleeping.
$now = 0;
$clock = static function () use (&$now): int {
    return $now;
};

$slots = new InMemoryBulkheadStore();
$bulkhead = new AdaptiveBulkhead(
    name: 'downstream',
    algorithm: new AimdLimit(timeout: Duration::millis(100), initialLimit: 8, minLimit: 5, maxLimit: 20),
    slots: $slots,
    states: new InMemoryLimitStateStore(),
    lease: Duration::seconds(30),
    window: new WindowPolicy(size: 5, minDuration: Duration::millis(200)),
    clock: $clock,
);

// Four long-running calls hold their slots throughout, so every request below
// starts with five in flight. minLimit stays above them: the limit only learns
// from calls it admits, and a floor at or below the held slots would starve it.
$busy = [];
for ($i = 0; $i < 4; ++$i) {
    $busy[] = $slots->tryAcquire('downstream', 100, Duration::seconds(30));
}

$phases = [
    'healthy (20 ms)' => 20_000,
    'degraded (250 ms)' => 250_000,
    'recovered (20 ms)' => 20_000,
];

foreach ($phases as $phase => $latencyMicros) {
    $rejected = 0;
    for ($i = 0; $i < 60; ++$i) {
        try {
            $bulkhead->call(static function () use (&$now, $latencyMicros): void {
                $now += $latencyMicros;
            });
        } catch (BulkheadFullException) {
            ++$rejected;
        }
    }

    printf("%-18s limit=%2d rejected=%d\n", $phase, $bulkhead->limit(), $rejected);
}
