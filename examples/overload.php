<?php

declare(strict_types=1);

use Rasuvaeff\ConcurrencyLimits\AimdLimit;
use Rasuvaeff\ConcurrencyLimits\Gradient2Limit;
use Rasuvaeff\ConcurrencyLimits\LimitAlgorithm;
use Rasuvaeff\ConcurrencyLimits\Sample;
use Rasuvaeff\ConcurrencyLimits\VegasLimit;
use Rasuvaeff\Duration\Duration;

require __DIR__ . '/../vendor/autoload.php';

// A downstream with N workers and 10 ms of service time: up to N calls answer in
// 10 ms, beyond that they queue and latency grows as 10 ms × inflight / N.
// Calls slower than 50 ms time out (dropped). Clients always have 200 calls ready.
// Each step below is one closed window fed straight into the algorithm.
$sample = static function (int $inflight, int $workers): Sample {
    $rtt = intdiv(10_000 * max($workers, $inflight), $workers);

    return new Sample(rttMicros: $rtt, inflight: $inflight, dropped: $rtt > 50_000);
};

$algorithms = [
    'AIMD' => new AimdLimit(timeout: Duration::millis(50), maxLimit: 200),
    'Vegas' => new VegasLimit(maxLimit: 200, jitter: static fn(): float => 1.0),
    'Gradient2' => new Gradient2Limit(maxLimit: 200),
];

$phases = [
    '40 workers' => 40,
    'outage: 10 workers' => 10,
    'back to 40 workers' => 40,
];

printf("%-20s %8s %8s %10s\n", 'phase (100 windows)', 'AIMD', 'Vegas', 'Gradient2');

/** @var array<string, \Rasuvaeff\ConcurrencyLimits\LimitEstimate> $estimates */
$estimates = array_map(static fn(LimitAlgorithm $a) => $a->initial(), $algorithms);

foreach ($phases as $phase => $workers) {
    $row = [];
    foreach ($algorithms as $name => $algorithm) {
        for ($window = 0; $window < 100; ++$window) {
            $inflight = min($estimates[$name]->limit(), 200);
            $estimates[$name] = $algorithm->update($estimates[$name], $sample($inflight, $workers));
        }
        $row[] = $estimates[$name]->limit();
    }

    printf("%-20s %8d %8d %10d\n", $phase, ...$row);
}

// AIMD settles where latency reaches its timeout (50 ms = 5× the workers here):
// it only reacts to drops. Vegas tracks the queue against the lowest round trip
// and stays near the worker count. Gradient2 sits between, by its 1.5 tolerance.
echo "\nAIMD targets the timeout, Vegas the worker count, Gradient2 in between.\n";
