<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests\Support;

use Rasuvaeff\ConcurrencyLimits\LimitObserver;

final class RecordingObserver implements LimitObserver
{
    /** @var list<array{string, int, int}> */
    public array $changes = [];

    #[\Override]
    public function limitChanged(string $name, int $previous, int $current): void
    {
        $this->changes[] = [$name, $previous, $current];
    }
}
