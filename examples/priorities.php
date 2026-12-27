<?php

declare(strict_types=1);

use Rasuvaeff\Bulkhead\BulkheadFullException;
use Rasuvaeff\Bulkhead\Sleeper\FakeSleeper;
use Rasuvaeff\ConcurrencyLimits\AdaptiveBulkhead;
use Rasuvaeff\ConcurrencyLimits\AdmissionRequest;
use Rasuvaeff\ConcurrencyLimits\AimdLimit;
use Rasuvaeff\ConcurrencyLimits\InMemoryAdaptiveStore;
use Rasuvaeff\ConcurrencyLimits\WaitPolicy;
use Rasuvaeff\Duration\Duration;

require __DIR__ . '/../vendor/autoload.php';

// Simulated time: a pause moves the clock instead of blocking.
$now = 0;
$clock = static function () use (&$now): int {
    return $now;
};

$store = new InMemoryAdaptiveStore(clock: $clock);
$bulkhead = new AdaptiveBulkhead(
    name: 'downstream',
    algorithm: new AimdLimit(timeout: Duration::millis(100), initialLimit: 10),
    store: $store,
    lease: Duration::seconds(30),
    clock: $clock,
    wait: new WaitPolicy(maxWait: Duration::millis(200), pollInterval: Duration::millis(50), pollJitter: 0.0),
    sleeper: new FakeSleeper(onSleep: static function (Duration $pause) use (&$now): void {
        $now += $pause->toMicros();
    }),
    onAccepted: static function (string $name, Duration $waited, int $share): void {
        printf("  share %3d%%: accepted after %d ms\n", $share, $waited->toMillis());
    },
    onRejected: static function (string $name, Duration $waited, int $share): void {
        printf("  share %3d%%: rejected after %d ms\n", $share, $waited->toMillis());
    },
);
$batch = $bulkhead->withShare(percent: 60);

$attempt = static function (string $title) use ($bulkhead, $batch): void {
    printf("%s: %d slots free, %d for batch\n", $title, $bulkhead->availableSlots(), $batch->availableSlots());
    foreach ([$bulkhead, $batch] as $caller) {
        try {
            $caller->call(static fn(): string => 'ok');
        } catch (BulkheadFullException) {
            // Degrade: skip the job, serve a cached answer, reply 503.
        }
    }
};

$attempt('idle');

// Six slots held for a long time: batch has used up its 60%, the rest has not.
for ($i = 0; $i < 6; ++$i) {
    $store->acquire('downstream', new AdmissionRequest(initialLimit: 10, lease: Duration::seconds(30)));
}
$attempt('busy');

// Four more are held for 120 ms: full for everyone, then room for important calls.
for ($i = 0; $i < 4; ++$i) {
    $store->acquire('downstream', new AdmissionRequest(initialLimit: 10, lease: Duration::millis(120)));
}
$attempt('full for 120 ms');
