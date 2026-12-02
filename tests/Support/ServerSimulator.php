<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests\Support;

use Rasuvaeff\ConcurrencyLimits\LimitAlgorithm;
use Rasuvaeff\ConcurrencyLimits\LimitEstimate;
use Rasuvaeff\ConcurrencyLimits\Sample;

/**
 * A server with $capacity workers and $baseLatencyMicros of service time: up to
 * capacity, calls answer in base latency; beyond it they queue, and latency grows
 * as `base × inflight / capacity`. A call slower than $timeoutMicros is dropped.
 * Each step is one closed window: inflight = min(limit, demand).
 */
final readonly class ServerSimulator
{
    /**
     * @param positive-int $capacity
     * @param positive-int $baseLatencyMicros
     * @param positive-int $timeoutMicros
     */
    public function __construct(
        public int $capacity,
        public int $baseLatencyMicros,
        public int $timeoutMicros,
    ) {}

    /**
     * @param positive-int $inflight
     */
    public function sample(int $inflight): Sample
    {
        $rtt = intdiv($this->baseLatencyMicros * max($this->capacity, $inflight), $this->capacity);

        return new Sample(rttMicros: $rtt, inflight: $inflight, dropped: $rtt > $this->timeoutMicros);
    }

    /**
     * @param positive-int $demand
     * @param int<0, max> $windows
     *
     * @return array{LimitEstimate, list<positive-int>} the final estimate and the limit after each window
     */
    public function run(LimitAlgorithm $algorithm, LimitEstimate $estimate, int $demand, int $windows): array
    {
        $limits = [];
        for ($i = 0; $i < $windows; ++$i) {
            $estimate = $algorithm->update(estimate: $estimate, sample: $this->sample(min($estimate->limit(), $demand)));
            $limits[] = $estimate->limit();
        }

        return [$estimate, $limits];
    }

    public function withCapacity(int $capacity): self
    {
        return new self(capacity: max(1, $capacity), baseLatencyMicros: $this->baseLatencyMicros, timeoutMicros: $this->timeoutMicros);
    }
}
