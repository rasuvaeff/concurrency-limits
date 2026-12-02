<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests\Support;

enum StoreAction
{
    case Acquire;
    case Release;
    case Advance;
    case Publish;
}
