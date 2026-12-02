<?php

declare(strict_types=1);

use Predis\Client;
use Rasuvaeff\ConcurrencyLimits\AdaptiveBulkhead;
use Rasuvaeff\ConcurrencyLimits\AimdLimit;
use Rasuvaeff\ConcurrencyLimits\LimitObserver;
use Rasuvaeff\ConcurrencyLimits\Redis\PredisScriptRunner;
use Rasuvaeff\ConcurrencyLimits\RedisAdaptiveStore;
use Rasuvaeff\ConcurrencyLimits\WindowPolicy;
use Rasuvaeff\Duration\Duration;

require __DIR__ . '/../vendor/autoload.php';

$host = getenv('REDIS_HOST');
if ($host === false || $host === '') {
    echo "skipped: set REDIS_HOST (and REDIS_PORT) to run against Redis\n";

    exit(0);
}

$client = new Client(['host' => $host, 'port' => (int) (getenv('REDIS_PORT') ?: 6379)]);
$store = new RedisAdaptiveStore(new PredisScriptRunner($client), keyPrefix: 'example:');

// One limit for every host that points at this Redis. The observer is where a
// metrics gauge or a log line would go.
$bulkhead = new AdaptiveBulkhead(
    name: 'example-' . bin2hex(random_bytes(4)),
    algorithm: new AimdLimit(timeout: Duration::millis(300), initialLimit: 5),
    store: $store,
    lease: Duration::seconds(30),
    window: new WindowPolicy(size: 5, minDuration: Duration::zero()),
    observer: new class implements LimitObserver {
        #[\Override]
        public function limitChanged(string $name, int $previous, int $current): void
        {
            printf("limit %d -> %d\n", $previous, $current);
        }
    },
);

// Fast calls with all five slots in use grow the limit by one per window.
$nest = static function (int $depth) use (&$nest, $bulkhead): void {
    if ($depth > 0) {
        $bulkhead->call(static fn() => $nest($depth - 1));
    }
};

for ($i = 0; $i < 3; ++$i) {
    $nest($bulkhead->limit());
}

printf("final limit %d, available %d\n", $bulkhead->limit(), $bulkhead->availableSlots());
