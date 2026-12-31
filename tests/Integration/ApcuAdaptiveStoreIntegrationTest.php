<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests\Integration;

use Rasuvaeff\ConcurrencyLimits\AdaptiveStore;
use Rasuvaeff\ConcurrencyLimits\AdmissionRequest;
use Rasuvaeff\ConcurrencyLimits\ApcuAdaptiveStore;
use Rasuvaeff\ConcurrencyLimits\EstimateSnapshot;
use Rasuvaeff\ConcurrencyLimits\LimitEstimate;
use Rasuvaeff\ConcurrencyLimits\Sample;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\AdaptiveStoreContract;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\FakeClock;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\Forks;
use Rasuvaeff\ConcurrencyLimits\WindowPolicy;
use Rasuvaeff\Duration\Duration;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

/**
 * Needs ext-apcu with apc.enable_cli=1 and ext-pcntl; fails without them —
 * an unavailable backend is "not checked", not "passed".
 */
#[Test]
#[Covers(ApcuAdaptiveStore::class)]
final class ApcuAdaptiveStoreIntegrationTest
{
    use AdaptiveStoreContract;

    private FakeClock $clock;
    private ApcuAdaptiveStore $store;

    #[BeforeTest]
    public function setUp(): void
    {
        Assert::true(ApcuAdaptiveStore::isAvailable(), 'ext-apcu with apc.enable_cli=1 is required');
        apcu_clear_cache();
        $this->clock = new FakeClock();
        $this->store = new ApcuAdaptiveStore(keyPrefix: 'it:', clock: $this->clock->now(...));
    }

    public function busyLockFailsClosed(): void
    {
        $store = new ApcuAdaptiveStore(keyPrefix: 'it:', lockMaxAttempts: 2, lockRetryMicros: 1, clock: $this->clock->now(...));
        $token = $store->acquire('svc', new AdmissionRequest(initialLimit: 5, lease: Duration::seconds(30)))->token ?? '';
        $store->publish('svc', 0, new LimitEstimate(limit: 4.0));
        apcu_add('it:lock:svc', true, 10);

        $rejected = $store->acquire('svc', new AdmissionRequest(initialLimit: 5, lease: Duration::seconds(30), sharePercent: 50));
        Assert::null($rejected->token);
        Assert::same([$rejected->limit, $rejected->allowed], [4, 2]);
        Assert::null($store->release('svc', $token, new Sample(rttMicros: 1, inflight: 1), new WindowPolicy(size: 1, minDuration: Duration::zero())));
        Assert::equals($store->publish('svc', 1, new LimitEstimate(limit: 9.0)), new EstimateSnapshot(estimate: new LimitEstimate(limit: 4.0), version: 1));
        Assert::same($store->activeCount('svc'), 1);

        apcu_delete('it:lock:svc');
        Assert::null($store->publish('svc', 1, new LimitEstimate(limit: 9.0)));
        Assert::same($store->limit('svc', 5), 9);
    }

    /**
     * One attempt with a 200 ms pause: ~200 ms. A second attempt (~400 ms) or
     * a missing pause (~0 ms) leaves [190, 350) ms, with room for a loaded host.
     */
    public function busyLockSpinsForItsBudget(): void
    {
        $store = new ApcuAdaptiveStore(keyPrefix: 'it:', lockMaxAttempts: 1, lockRetryMicros: 200_000);
        apcu_add('it:lock:svc', true, 10);

        $started = hrtime(as_number: true);
        $store->acquire('svc', new AdmissionRequest(initialLimit: 5, lease: Duration::seconds(30)));
        $elapsedMillis = intdiv(hrtime(as_number: true) - $started, 1_000_000);

        Assert::true($elapsedMillis >= 190 && $elapsedMillis < 350, "spun {$elapsedMillis} ms");
    }

    public function stateKeyCannotCollideWithALockKey(): void
    {
        $this->store->acquire('lock:svc', new AdmissionRequest(initialLimit: 1, lease: Duration::seconds(30)));

        Assert::same($this->store->acquire('svc', new AdmissionRequest(initialLimit: 1, lease: Duration::seconds(30)))->inflight, 1);
    }

    public function idleStateExpiresWithItsTtl(): void
    {
        $store = new ApcuAdaptiveStore(keyPrefix: 'it:', stateTtl: Duration::seconds(30));
        $store->publish('svc', 0, new LimitEstimate(limit: 4.0));

        $info = apcu_key_info('it:state:svc');
        Assert::same(\is_array($info) ? $info['ttl'] : null, 30);

        (new ApcuAdaptiveStore(keyPrefix: 'default:'))->publish('svc', 0, new LimitEstimate(limit: 4.0));
        $default = apcu_key_info('default:state:svc');
        Assert::same(\is_array($default) ? $default['ttl'] : null, 86_400);
    }

    /**
     * Eight workers hammer one name: the limit is never exceeded, no sample is
     * lost and every full window is claimed exactly once.
     */
    public function aRunningCallOutlivesTheStateTtl(): void
    {
        $store = new ApcuAdaptiveStore(keyPrefix: 'it:', stateTtl: Duration::seconds(1), clock: $this->clock->now(...));
        $request = new AdmissionRequest(initialLimit: 1, lease: Duration::seconds(30));
        Assert::notNull($store->acquire('svc', $request)->token);

        // a whole second above the lease, so that the entry never goes first
        Assert::same(apcu_key_info('it:state:svc')['ttl'] ?? 0, 31);
    }

    public function workersShareSlotsAndWindowsAtomically(): void
    {
        // A generous spin budget: a release that gives up on the lock drops its
        // sample, which would break the exact window count under a loaded host.
        $store = new ApcuAdaptiveStore(keyPrefix: 'it:', lockMaxAttempts: 10_000, lockRetryMicros: 100);
        $policy = new WindowPolicy(size: 10, minDuration: Duration::zero());
        foreach (['active', 'violations', 'admitted', 'closed'] as $counter) {
            apcu_store("count:{$counter}", 0);
        }

        Forks::run(8, static function () use ($store, $policy): void {
            for ($i = 0; $i < 300; ++$i) {
                $admission = $store->acquire('svc', new AdmissionRequest(initialLimit: 3, lease: Duration::seconds(30)));
                if ($admission->token === null) {
                    continue;
                }
                apcu_inc('count:admitted');
                if (apcu_inc('count:active') > 3) {
                    apcu_inc('count:violations');
                }
                apcu_dec('count:active');
                if ($store->release('svc', $admission->token, new Sample(rttMicros: 10, inflight: 1), $policy) instanceof \Rasuvaeff\ConcurrencyLimits\ClosedWindow) {
                    apcu_inc('count:closed');
                }
            }
        });

        $admitted = apcu_fetch('count:admitted');
        Assert::same(apcu_fetch('count:violations'), 0);
        Assert::true(\is_int($admitted) && $admitted >= 300);
        Assert::same(apcu_fetch('count:closed'), intdiv(\is_int($admitted) ? $admitted : 0, 10));
        Assert::same($store->activeCount('svc'), 0);
    }

    #[\Override]
    protected function store(): AdaptiveStore
    {
        return $this->store;
    }

    #[\Override]
    protected function wait(int $micros): void
    {
        $this->clock->advance($micros);
    }
}
