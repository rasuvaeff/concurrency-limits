<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests\Support;

use Rasuvaeff\ConcurrencyLimits\AdaptiveStore;

final class StoreHarness
{
    public const string NAME = 'model';

    /** @var array<int, string> handle => token */
    public array $tokens = [];

    public function __construct(
        public readonly AdaptiveStore $store,
        public readonly ?FakeClock $clock = null,
    ) {}
}
