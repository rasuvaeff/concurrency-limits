<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests\Support;

use Rasuvaeff\Bulkhead\Sleeper\SleeperInterface;
use Rasuvaeff\Duration\Duration;

/**
 * Concurrent callers in virtual time: each is a fiber, a sleep parks it, and
 * the clock jumps to whoever wakes next. Deterministic, and seconds of load
 * cost milliseconds.
 */
final class FiberWorld implements SleeperInterface
{
    /** @var list<array{int, int, \Fiber<mixed, mixed, mixed, mixed>}> wake time, order, fiber */
    private array $parked = [];
    private int $order = 0;

    public function __construct(
        public readonly FakeClock $clock,
    ) {}

    public function spawn(\Closure $caller): void
    {
        $this->parked[] = [$this->clock->now(), ++$this->order, new \Fiber($caller)];
    }

    #[\Override]
    public function sleep(Duration $duration): void
    {
        \Fiber::suspend($duration->toMicros());
    }

    /**
     * Lets $micros of virtual time pass. Callers still parked then stay parked
     * for the next run.
     */
    public function run(int $micros): void
    {
        $end = $this->clock->now() + $micros;

        while ($this->parked !== []) {
            $next = min($this->parked);
            if ($next[0] > $end) {
                break;
            }
            unset($this->parked[array_search($next, $this->parked, strict: true)]);
            $this->parked = array_values($this->parked);
            $this->clock->advance($next[0] - $this->clock->now());

            $fiber = $next[2];
            $pause = $fiber->isStarted() ? $fiber->resume() : $fiber->start();
            if (!$fiber->isTerminated()) {
                \assert(\is_int($pause));
                $this->parked[] = [$this->clock->now() + $pause, ++$this->order, $fiber];
            }
        }

        $this->clock->advance($end - $this->clock->now());
    }
}
