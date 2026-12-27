<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests\Support;

use Rasuvaeff\ConcurrencyLimits\AdaptiveStore;
use Rasuvaeff\ConcurrencyLimits\AdmissionRequest;
use Rasuvaeff\ConcurrencyLimits\ClosedWindow;
use Rasuvaeff\ConcurrencyLimits\EstimateSnapshot;
use Rasuvaeff\ConcurrencyLimits\LimitEstimate;
use Rasuvaeff\ConcurrencyLimits\Sample;
use Rasuvaeff\ConcurrencyLimits\WindowPolicy;
use Rasuvaeff\Duration\Duration;
use Testo\Assert;

/**
 * Behaviour every {@see AdaptiveStore} shares. A test class using it provides
 * the store under test and a way to let store time pass.
 */
trait AdaptiveStoreContract
{
    abstract protected function store(): AdaptiveStore;

    abstract protected function wait(int $micros): void;

    public function admitsUpToTheLimitCountingItselfThenRejects(): void
    {
        $store = $this->store();
        $first = $store->acquire('svc', new AdmissionRequest(initialLimit: 2, lease: Duration::seconds(30)));
        $second = $store->acquire('svc', new AdmissionRequest(initialLimit: 2, lease: Duration::seconds(30)));
        $third = $store->acquire('svc', new AdmissionRequest(initialLimit: 2, lease: Duration::seconds(30)));

        Assert::same([$first->inflight, $first->limit], [1, 2]);
        Assert::same([$second->inflight, $second->limit], [2, 2]);
        Assert::same(\strlen($first->token ?? ''), 32);
        Assert::true($first->token !== $second->token);
        Assert::null($third->token);
        Assert::same([$third->inflight, $third->limit], [0, 2]);
        Assert::same($store->activeCount('svc'), 2);
    }

    public function aSmallerShareIsRejectedWhileTheWholeLimitStillAdmits(): void
    {
        $store = $this->store();
        $batch = new AdmissionRequest(initialLimit: 5, lease: Duration::seconds(30), sharePercent: 60);
        $all = new AdmissionRequest(initialLimit: 5, lease: Duration::seconds(30));

        $first = $store->acquire('svc', $batch);
        Assert::same([$first->limit, $first->allowed, $first->inflight], [5, 3, 1]);
        $store->acquire('svc', $all);
        $store->acquire('svc', $all);

        $rejected = $store->acquire('svc', $batch);
        Assert::same([$rejected->token, $rejected->limit, $rejected->allowed], [null, 5, 3]);
        Assert::same($store->acquire('svc', $all)->inflight, 4);
        Assert::same($store->acquire('svc', $all)->inflight, 5);
        Assert::null($store->acquire('svc', $all)->token);
    }

    /**
     * 0.29 × 100 is 28.999… in floating point: PHP and Lua must both say 29.
     */
    public function shareIsExactWhereFloatingPointIsNot(): void
    {
        $store = $this->store();
        $request = new AdmissionRequest(initialLimit: 100, lease: Duration::seconds(30), sharePercent: 29);

        for ($i = 1; $i <= 29; ++$i) {
            Assert::same($store->acquire('svc', $request)->inflight, $i);
        }

        Assert::null($store->acquire('svc', $request)->token);
    }

    public function releaseFreesTheSlot(): void
    {
        $store = $this->store();
        $token = $store->acquire('svc', new AdmissionRequest(initialLimit: 1, lease: Duration::seconds(30)))->token ?? '';

        Assert::null($store->release('svc', $token, null, new WindowPolicy()));
        Assert::same($store->activeCount('svc'), 0);
        Assert::true($store->acquire('svc', new AdmissionRequest(initialLimit: 1, lease: Duration::seconds(30)))->token !== null);
    }

    public function expiredSlotIsReclaimed(): void
    {
        $store = $this->store();
        $store->acquire('svc', new AdmissionRequest(initialLimit: 1, lease: Duration::millis(1)));
        $this->wait(5_000);

        Assert::same($store->activeCount('svc'), 0);
        Assert::same($store->acquire('svc', new AdmissionRequest(initialLimit: 1, lease: Duration::seconds(30)))->inflight, 1);
    }

    public function unknownNameIsEnforcedAtTheInitialLimit(): void
    {
        $store = $this->store();

        Assert::same($store->limit('fresh', 7), 7);
        Assert::same($store->activeCount('fresh'), 0);
    }

    public function namesAreIsolated(): void
    {
        $store = $this->store();
        $store->acquire('a', new AdmissionRequest(initialLimit: 1, lease: Duration::seconds(30)));
        $store->publish('a', 0, new LimitEstimate(limit: 3.0));

        Assert::true($store->acquire('b', new AdmissionRequest(initialLimit: 1, lease: Duration::seconds(30)))->token !== null);
        Assert::same($store->limit('b', 5), 5);
        Assert::same($store->activeCount('b'), 1);
    }

    public function windowClosesOnceAndIsClaimedByTheClosingCaller(): void
    {
        $store = $this->store();
        $policy = new WindowPolicy(size: 2, minDuration: Duration::zero());

        Assert::null($this->releaseWith($store, new Sample(rttMicros: 100, inflight: 3), $policy));
        $closed = $this->releaseWith($store, new Sample(rttMicros: 301, inflight: 1, dropped: true), $policy);

        Assert::equals($closed, new ClosedWindow(
            aggregate: new Sample(rttMicros: 200, inflight: 3, dropped: true),
            basis: new EstimateSnapshot(estimate: null, version: 0),
        ));
        Assert::null($this->releaseWith($store, new Sample(rttMicros: 100, inflight: 1), $policy));
        Assert::equals(
            $this->releaseWith($store, new Sample(rttMicros: 100, inflight: 1), $policy)?->aggregate,
            new Sample(rttMicros: 100, inflight: 1),
        );
    }

    public function releaseWithoutSampleLeavesTheWindowAlone(): void
    {
        $store = $this->store();
        $policy = new WindowPolicy(size: 1, minDuration: Duration::zero());
        $token = $store->acquire('svc', new AdmissionRequest(initialLimit: 5, lease: Duration::seconds(30)))->token ?? '';

        Assert::null($store->release('svc', $token, null, $policy));
        Assert::true($this->releaseWith($store, new Sample(rttMicros: 1, inflight: 1), $policy) instanceof ClosedWindow);
    }

    public function windowWaitsForItsMinimumDuration(): void
    {
        $store = $this->store();
        $policy = new WindowPolicy(size: 1, minDuration: Duration::millis(20));

        Assert::null($this->releaseWith($store, new Sample(rttMicros: 10, inflight: 1), $policy));
        $this->wait(25_000);

        Assert::equals(
            $this->releaseWith($store, new Sample(rttMicros: 30, inflight: 2), $policy)?->aggregate,
            new Sample(rttMicros: 20, inflight: 2),
        );
    }

    public function publishEnforcesTheEstimateAndBumpsTheVersion(): void
    {
        $store = $this->store();
        $estimate = new LimitEstimate(
            limit: 2.7000000000000002,
            baselineRttMicros: 1_234,
            probeCount: 7,
            probeJitter: 0.1 + 0.2,
            longRttMicros: 1_000.0 / 3.0,
            longRttSamples: 10,
            longRttSumMicros: 1e15 + 0.5,
        );

        Assert::null($store->publish('svc', 0, $estimate));
        Assert::same($store->limit('svc', 20), 2);
        Assert::same($store->acquire('svc', new AdmissionRequest(initialLimit: 20, lease: Duration::seconds(30)))->limit, 2);
        Assert::equals($store->publish('svc', 0, new LimitEstimate(limit: 9.0)), new EstimateSnapshot(estimate: $estimate, version: 1));

        $policy = new WindowPolicy(size: 1, minDuration: Duration::zero());
        Assert::equals(
            $this->releaseWith($store, new Sample(rttMicros: 5, inflight: 1), $policy)?->basis,
            new EstimateSnapshot(estimate: $estimate, version: 1),
        );
        Assert::null($store->publish('svc', 1, new LimitEstimate(limit: 9.0)));
        Assert::same($store->limit('svc', 20), 9);
    }

    public function conflictBeforeAnyPublishReportsNoEstimate(): void
    {
        $store = $this->store();

        Assert::equals($store->publish('svc', 3, new LimitEstimate(limit: 4.0)), new EstimateSnapshot(estimate: null, version: 0));
        Assert::same($store->limit('svc', 20), 20);
    }

    private function releaseWith(AdaptiveStore $store, Sample $sample, WindowPolicy $policy): ?ClosedWindow
    {
        $token = $store->acquire('svc', new AdmissionRequest(initialLimit: 100, lease: Duration::seconds(30)))->token ?? '';

        return $store->release('svc', $token, $sample, $policy);
    }
}
