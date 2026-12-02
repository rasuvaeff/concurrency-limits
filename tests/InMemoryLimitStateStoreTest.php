<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests;

use Rasuvaeff\ConcurrencyLimits\InMemoryLimitStateStore;
use Rasuvaeff\ConcurrencyLimits\LimitEstimate;
use Rasuvaeff\ConcurrencyLimits\LimitState;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(InMemoryLimitStateStore::class)]
final class InMemoryLimitStateStoreTest
{
    public function unknownNameHasNoState(): void
    {
        Assert::null((new InMemoryLimitStateStore())->get('svc'));
    }

    public function updateStoresAndReturnsMutatorResult(): void
    {
        $store = new InMemoryLimitStateStore();
        $seen = [];

        $first = $store->update('svc', static function (?LimitState $current) use (&$seen): LimitState {
            $seen[] = $current;

            return new LimitState(estimate: new LimitEstimate(limit: 5.0));
        });
        $second = $store->update('svc', static function (?LimitState $current) use (&$seen): LimitState {
            $seen[] = $current;

            return new LimitState(estimate: new LimitEstimate(limit: 6.0));
        });

        Assert::same($seen, [null, $first]);
        Assert::same($store->get('svc'), $second);
        Assert::null($store->get('other'));
    }
}
