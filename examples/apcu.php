<?php

declare(strict_types=1);

use Rasuvaeff\Bulkhead\BulkheadFullException;
use Rasuvaeff\ConcurrencyLimits\AdaptiveBulkhead;
use Rasuvaeff\ConcurrencyLimits\AimdLimit;
use Rasuvaeff\ConcurrencyLimits\ApcuAdaptiveStore;
use Rasuvaeff\Duration\Duration;

require __DIR__ . '/../vendor/autoload.php';

if (!ApcuAdaptiveStore::isAvailable()) {
    echo "skipped: needs ext-apcu with apc.enable_cli=1\n";

    exit(0);
}

// Two store instances stand in for two PHP-FPM workers on one host: APCu is the
// shared memory between them, so slots and the learned limit are shared.
$name = 'example-' . bin2hex(random_bytes(4));
$algorithm = new AimdLimit(timeout: Duration::millis(300), initialLimit: 3, minLimit: 1, maxLimit: 10);
$workerA = new AdaptiveBulkhead(name: $name, algorithm: $algorithm, store: new ApcuAdaptiveStore(), lease: Duration::seconds(30));
$workerB = new AdaptiveBulkhead(name: $name, algorithm: $algorithm, store: new ApcuAdaptiveStore(), lease: Duration::seconds(30));

// Worker A is inside three calls at once; worker B sees no free slot.
$workerA->call(static function () use ($workerA, $workerB): void {
    $workerA->call(static function () use ($workerA, $workerB): void {
        $workerA->call(static function () use ($workerB): void {
            printf("A holds 3 slots, B sees available=%d\n", $workerB->availableSlots());

            try {
                $workerB->call(static fn(): null => null);
            } catch (BulkheadFullException $e) {
                printf("B rejected: limit %d reached\n", $e->maxConcurrent);
            }
        });
    });
});

printf("after A returns, B sees available=%d, limit=%d\n", $workerB->availableSlots(), $workerB->limit());
