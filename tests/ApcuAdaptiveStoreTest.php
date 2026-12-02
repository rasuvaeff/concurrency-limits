<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests;

use Rasuvaeff\ConcurrencyLimits\ApcuAdaptiveStore;
use Rasuvaeff\Duration\Duration;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

/**
 * Behaviour runs in tests/Integration, where ext-apcu is loaded.
 */
#[Test]
#[Covers(ApcuAdaptiveStore::class)]
final class ApcuAdaptiveStoreTest
{
    public function isAvailableReflectsTheExtension(): void
    {
        Assert::same(ApcuAdaptiveStore::isAvailable(), \extension_loaded('apcu') && apcu_enabled());
    }

    public function acceptsMinimalLockTuning(): void
    {
        Assert::instanceOf(new ApcuAdaptiveStore(lockMaxAttempts: 1, lockRetryMicros: 1), ApcuAdaptiveStore::class);
    }

    public function rejectsNonPositiveLockMaxAttempts(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Lock max attempts must be greater than or equal to 1');

        new ApcuAdaptiveStore(lockMaxAttempts: 0);
    }

    public function rejectsNonPositiveLockRetryMicros(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Lock retry micros must be greater than or equal to 1');

        new ApcuAdaptiveStore(lockRetryMicros: 0);
    }

    public function rejectsStateTtlBelowOneSecond(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('State TTL must be at least 1 second');

        new ApcuAdaptiveStore(stateTtl: Duration::micros(999_999));
    }

    public function acceptsStateTtlOfOneSecond(): void
    {
        Assert::instanceOf(new ApcuAdaptiveStore(stateTtl: Duration::seconds(1)), ApcuAdaptiveStore::class);
    }
}
