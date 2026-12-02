<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests\Support;

final class FakeClock
{
    public function __construct(
        private int $nowMicros = 1_000_000,
    ) {}

    public function now(): int
    {
        return $this->nowMicros;
    }

    public function advance(int $micros): void
    {
        $this->nowMicros += $micros;
    }
}
