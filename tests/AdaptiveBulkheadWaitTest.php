<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests;

use Rasuvaeff\Bulkhead\BulkheadFullException;
use Rasuvaeff\Bulkhead\Sleeper\FakeSleeper;
use Rasuvaeff\Bulkhead\Sleeper\SleeperInterface;
use Rasuvaeff\ConcurrencyLimits\AdaptiveBulkhead;
use Rasuvaeff\ConcurrencyLimits\AdmissionRequest;
use Rasuvaeff\ConcurrencyLimits\AimdLimit;
use Rasuvaeff\ConcurrencyLimits\Sample;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\FakeClock;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\FiberWorld;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\RecordingStore;
use Rasuvaeff\ConcurrencyLimits\WaitPolicy;
use Rasuvaeff\ConcurrencyLimits\WindowPolicy;
use Rasuvaeff\Context\Context;
use Rasuvaeff\Context\ContextCancelledException;
use Rasuvaeff\Context\ContextExpiredException;
use Rasuvaeff\Context\Testing\FakeTimeSource;
use Rasuvaeff\Duration\Duration;
use Rasuvaeff\Resilience\Pipeline;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

/**
 * Shares, waiting for a slot and the context budget of {@see AdaptiveBulkhead}.
 */
#[Test]
#[Covers(AdaptiveBulkhead::class)]
final class AdaptiveBulkheadWaitTest
{
    private FakeClock $clock;
    private RecordingStore $store;
    private FakeTimeSource $time;
    private FakeSleeper $sleeper;

    /** @var list<array{string, string, int, int}> outcome, name, waited ms, share */
    private array $events;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->clock = new FakeClock();
        $this->store = new RecordingStore($this->clock);
        $this->time = new FakeTimeSource();
        $this->sleeper = new FakeSleeper(onSleep: $this->pass(...));
        $this->events = [];
    }

    public function shareLimitsLessImportantCallsOnly(): void
    {
        $bulkhead = $this->bulkhead(limit: 5);
        $batch = $bulkhead->withShare(percent: 60);
        $this->hold(slots: 2);

        Assert::same($batch->call(static fn(): int => 1), 1);
        Assert::same([$bulkhead->availableSlots(), $batch->availableSlots()], [3, 1]);

        $this->hold(slots: 1);
        Assert::same([$bulkhead->availableSlots(), $batch->availableSlots()], [2, 0]);
        Assert::same([$batch->limit(), $batch->name()], [5, 'svc']);
        Assert::same($bulkhead->call(static fn(): int => 2), 2);

        try {
            $batch->call(static fn(): int => 3);
            Assert::true(actual: false);
        } catch (BulkheadFullException $e) {
            Assert::same($e->maxConcurrent, 3);
        }
    }

    public function aLaterShareReplacesTheEarlierOne(): void
    {
        $batch = $this->bulkhead(limit: 10)->withShare(percent: 50)->withShare(percent: 80);

        Assert::same($batch->availableSlots(), 8);
        Assert::same($batch->withShare(percent: 100)->availableSlots(), 10);
    }

    public function rejectsAnInvalidShare(): void
    {
        $bulkhead = $this->bulkhead(limit: 10);

        Expect::exception(\InvalidArgumentException::class)->withMessage('Share percent must be between 1 and 100');

        $bulkhead->withShare(percent: 101);
    }

    public function withoutAPolicyItNeverSleeps(): void
    {
        $bulkhead = $this->bulkhead(limit: 1);
        $this->hold(slots: 1);

        $this->assertRejected($bulkhead, waitedMs: 0);
        Assert::same($this->sleeper->slept(), []);
        Assert::same($this->events, [['rejected', 'svc', 0, 100]]);
    }

    public function takesASlotFreedDuringTheWait(): void
    {
        $bulkhead = $this->bulkhead(limit: 1, wait: $this->policy(maxWaitMs: 200));
        $this->hold(slots: 1, leaseMs: 120);

        $bulkhead->call(function (): void {
            $this->clock->advance(7_000);
        });

        Assert::same($this->sleptMs(), [50, 50, 50]);
        Assert::same($this->events, [['accepted', 'svc', 150, 100]]);
        Assert::equals($this->store->released, [new Sample(rttMicros: 7_000, inflight: 1)], 'the wait is not part of the round trip');
    }

    public function rejectsAfterTheWholeWaitWithOneLastAttempt(): void
    {
        $bulkhead = $this->bulkhead(limit: 1, wait: $this->policy(maxWaitMs: 120));
        $this->hold(slots: 1, leaseMs: 121);

        $this->assertRejected($bulkhead, waitedMs: 120);
        Assert::same($this->sleptMs(), [50, 50, 20]);
        Assert::same($this->events, [['rejected', 'svc', 120, 100]]);
        Assert::same($this->store->released, []);
    }

    public function aSlotFreedExactlyAtTheEndOfTheWaitIsTaken(): void
    {
        $bulkhead = $this->bulkhead(limit: 1, wait: $this->policy(maxWaitMs: 120));
        $this->hold(slots: 1, leaseMs: 120);

        Assert::same($bulkhead->call(static fn(): string => 'ok'), 'ok');
    }

    /**
     * A sleep that takes longer than asked (or a store that spins on its lock)
     * counts against the wait.
     */
    public function timeLostOutsideThePausesCountsAsWaiting(): void
    {
        $sleeper = new FakeSleeper(onSleep: fn(): null => $this->clock->advance(90_000));
        $bulkhead = $this->bulkhead(limit: 1, wait: $this->policy(maxWaitMs: 200), sleeper: $sleeper);
        $this->hold(slots: 1);

        $this->assertRejected($bulkhead, waitedMs: 270);
        Assert::same(array_map(static fn(Duration $d): int => $d->toMillis(), $sleeper->slept()), [50, 50, 20]);
    }

    public function aClockThatStandsStillDoesNotWaitForever(): void
    {
        $sleeper = new FakeSleeper();
        $bulkhead = $this->bulkhead(limit: 1, wait: $this->policy(maxWaitMs: 120), sleeper: $sleeper);
        $this->hold(slots: 1);

        $this->assertRejected($bulkhead, waitedMs: 120);
        Assert::same(\count($sleeper->slept()), 3);
    }

    public function aClockSteppingBackDoesNotShortenTheWait(): void
    {
        $sleeper = new FakeSleeper(onSleep: fn(): null => $this->clock->advance(-10_000));
        $bulkhead = $this->bulkhead(limit: 1, wait: $this->policy(maxWaitMs: 100), sleeper: $sleeper);
        $this->hold(slots: 1);

        $this->assertRejected($bulkhead, waitedMs: 100);
    }

    public function waitingBatchLetsImportantCallsPass(): void
    {
        $bulkhead = $this->bulkhead(limit: 2, wait: $this->policy(maxWaitMs: 100));
        $this->hold(slots: 1);

        $this->assertRejected($bulkhead->withShare(percent: 50), waitedMs: 100);
        Assert::same($bulkhead->call(static fn(): string => 'ok'), 'ok');
        Assert::same($this->events, [['rejected', 'svc', 100, 50], ['accepted', 'svc', 0, 100]]);
    }

    public function throwingOnAcceptedGivesTheSlotBackWithoutASample(): void
    {
        $bulkhead = $this->bulkhead(limit: 1, onAccepted: static fn(): never => throw new \RuntimeException('observer'));

        try {
            $bulkhead->call(static fn(): never => throw new \LogicException('must not run'));
            Assert::true(actual: false);
        } catch (\RuntimeException $e) {
            Assert::same($e->getMessage(), 'observer');
        }

        Assert::same($this->store->activeCount('svc'), 0);
        Assert::same($this->store->released, [null]);
    }

    /**
     * The lease starts when the slot is taken: a slow observer that uses it up
     * is overload, not a healthy call.
     */
    public function timeSpentInOnAcceptedCountsTowardsTheLease(): void
    {
        $bulkhead = $this->bulkhead(limit: 1, onAccepted: fn(): null => $this->clock->advance(10_000_000));

        $bulkhead->call(static fn(): int => 1);

        Assert::equals($this->store->released, [new Sample(rttMicros: 10_000_000, inflight: 1, dropped: true)]);
    }

    public function anExpiredContextTakesNoSlot(): void
    {
        [$context] = Context::background(timeSource: $this->time)->withTimeout(seconds: 0.1);
        $bulkhead = $this->bulkhead(limit: 5)->withContext($context);
        $this->time->advanceMs(100);

        try {
            $bulkhead->call(static fn(): never => throw new \LogicException('must not run'));
            Assert::true(actual: false);
        } catch (ContextExpiredException) {
            Assert::same($this->store->activeCount('svc'), 0);
            Assert::same($this->events, []);
        }
    }

    public function theWaitEndsWithTheContextBudget(): void
    {
        [$context] = Context::background(timeSource: $this->time)->withTimeout(seconds: 0.08);
        $bulkhead = $this->bulkhead(limit: 1, wait: $this->policy(maxWaitMs: 500))->withContext($context);
        $this->hold(slots: 1);

        try {
            $bulkhead->call(static fn(): int => 1);
            Assert::true(actual: false);
        } catch (ContextExpiredException) {
            Assert::same($this->sleptMs(), [50, 30]);
            Assert::same($this->events, [], 'a spent budget is not a full bulkhead');
        }
    }

    /**
     * A budget below a millisecond still pauses for one: a zero pause would spin.
     */
    public function aSubMillisecondBudgetPausesForOneMillisecond(): void
    {
        [$context] = Context::background(timeSource: $this->time)->withDeadline($this->time->nowNs() + 400_000);
        $bulkhead = $this->bulkhead(limit: 1, wait: $this->policy(maxWaitMs: 500))->withContext($context);
        $this->hold(slots: 1);

        try {
            $bulkhead->call(static fn(): int => 1);
            Assert::true(actual: false);
        } catch (ContextExpiredException) {
            Assert::same($this->sleptMs(), [1]);
        }
    }

    public function cancellationDuringTheWaitEndsIt(): void
    {
        [$context, $controller] = Context::background(timeSource: $this->time)->withCancel();
        $sleeper = new FakeSleeper(onSleep: static fn(): null => $controller->cancel());
        $bulkhead = $this->bulkhead(limit: 1, wait: $this->policy(maxWaitMs: 500), sleeper: $sleeper)->withContext($context);
        $this->hold(slots: 1);

        Expect::exception(ContextCancelledException::class);

        $bulkhead->call(static fn(): int => 1);
    }

    public function aContextWithoutADeadlineWaitsTheWholePolicy(): void
    {
        $bulkhead = $this->bulkhead(limit: 1, wait: $this->policy(maxWaitMs: 100))
            ->withContext(Context::background(timeSource: $this->time));
        $this->hold(slots: 1);

        $this->assertRejected($bulkhead, waitedMs: 100);
    }

    public function shareAndContextCombineInEitherOrder(): void
    {
        [$context] = Context::background(timeSource: $this->time)->withTimeout(seconds: 0.05);
        $bulkhead = $this->bulkhead(limit: 10);
        $orders = [
            $bulkhead->withShare(percent: 50)->withContext($context),
            $bulkhead->withContext($context)->withShare(percent: 50),
        ];
        $this->time->advanceMs(50);

        foreach ($orders as $order) {
            Assert::same($order->availableSlots(), 5);

            try {
                $order->call(static fn(): int => 1);
                Assert::true(actual: false);
            } catch (ContextExpiredException) {
                Assert::same($this->store->activeCount('svc'), 0);
            }
        }

        Assert::same($bulkhead->availableSlots(), 10, 'the original is untouched');
        Assert::same($bulkhead->call(static fn(): int => 1), 1);
    }

    public function resiliencePipelineCapsTheWaitByItsContext(): void
    {
        [$context] = Context::background(timeSource: $this->time)->withTimeout(seconds: 0.08);
        $pipeline = Pipeline::for('svc')->bulkhead($this->bulkhead(limit: 1, wait: $this->policy(maxWaitMs: 500)))->build();
        $this->hold(slots: 1);

        try {
            $pipeline->call(static fn(): int => 1, context: $context);
            Assert::true(actual: false);
        } catch (ContextExpiredException) {
            Assert::same($this->sleptMs(), [50, 30]);
        }
    }

    public function sleepsForRealByDefault(): void
    {
        $bulkhead = new AdaptiveBulkhead(
            name: 'svc',
            algorithm: new AimdLimit(timeout: Duration::seconds(1), initialLimit: 1),
            store: $this->store,
            lease: Duration::seconds(10),
            wait: new WaitPolicy(maxWait: Duration::millis(20), pollInterval: Duration::millis(5)),
        );
        $this->hold(slots: 1);
        $started = hrtime(as_number: true);

        try {
            $bulkhead->call(static fn(): int => 1);
            Assert::true(actual: false);
        } catch (BulkheadFullException $e) {
            Assert::true(($e->waited?->toMillis() ?? 0) >= 20);
            // The Windows runner returns from usleep() early, hence not 20 ms.
            Assert::true(hrtime(as_number: true) - $started >= 5_000_000);
        }
    }

    /**
     * Ninety callers, a third of them background with a 60% share, wait in front of
     * a downstream that loses half its capacity and gets it back. AIMD settles
     * near twice the capacity (its timeout is twice the base latency).
     */
    public function limitFollowsCapacityWithWaitersInFront(): void
    {
        $world = new FiberWorld($this->clock);
        $bulkhead = new AdaptiveBulkhead(
            name: 'svc',
            algorithm: new AimdLimit(timeout: Duration::millis(20), initialLimit: 20, minLimit: 2),
            store: $this->store,
            lease: Duration::seconds(5),
            window: new WindowPolicy(size: 10, minDuration: Duration::millis(50)),
            clock: $this->clock->now(...),
            wait: new WaitPolicy(maxWait: Duration::millis(30), pollInterval: Duration::millis(5), pollJitter: 0.0),
            sleeper: $world,
        );
        $capacity = 16;
        $overShare = 0;
        /** @var array<int, array{int, int}> $calls share => served, rejected */
        $calls = [100 => [0, 0], 60 => [0, 0]];

        for ($i = 0; $i < 90; ++$i) {
            $share = $i % 3 === 0 ? 60 : 100;
            $caller = $bulkhead->withShare(percent: $share);
            $world->spawn(function () use ($world, $caller, $share, &$capacity, &$overShare, &$calls): void {
                while (true) {
                    try {
                        $caller->call(function () use ($world, $caller, $share, &$capacity, &$overShare): void {
                            $inflight = $this->store->activeCount('svc');
                            $allowed = (new AdmissionRequest(initialLimit: 20, lease: Duration::seconds(5), sharePercent: $share))->allowed($caller->limit());
                            $overShare += $inflight > $allowed ? 1 : 0;
                            $world->sleep(Duration::micros(intdiv(10_000 * max($capacity, $inflight), $capacity)));
                        });
                        ++$calls[$share][0];
                    } catch (BulkheadFullException) {
                        ++$calls[$share][1];
                        $world->sleep(Duration::millis(10));
                    }
                }
            });
        }

        $limits = [];
        foreach ([16, 8, 16] as $capacity) {
            $world->run(micros: 3_000_000);
            $limits[] = $bulkhead->limit();
        }

        Assert::same($overShare, 0);
        Assert::true($limits[0] >= 24 && $limits[0] <= 33, 'healthy: ' . $limits[0]);
        Assert::true($limits[1] >= 12 && $limits[1] <= 17, 'degraded: ' . $limits[1]);
        Assert::true($limits[2] >= 24 && $limits[2] <= 33, 'recovered: ' . $limits[2]);
        $lost = static fn(array $c): float => $c[1] / max(1, $c[0] + $c[1]);
        Assert::true($lost($calls[60]) > $lost($calls[100]), \sprintf('background lost %.3f, important %.3f', $lost($calls[60]), $lost($calls[100])));
    }

    private function bulkhead(int $limit, ?WaitPolicy $wait = null, ?SleeperInterface $sleeper = null, ?\Closure $onAccepted = null): AdaptiveBulkhead
    {
        $record = fn(string $outcome): \Closure => function (string $name, Duration $waited, int $share) use ($outcome): void {
            $this->events[] = [$outcome, $name, $waited->toMillis(), $share];
        };

        return new AdaptiveBulkhead(
            name: 'svc',
            algorithm: new AimdLimit(timeout: Duration::seconds(1), initialLimit: $limit),
            store: $this->store,
            lease: Duration::seconds(10),
            clock: $this->clock->now(...),
            wait: $wait,
            sleeper: $sleeper ?? $this->sleeper,
            onAccepted: $onAccepted ?? $record('accepted'),
            onRejected: $record('rejected'),
        );
    }

    private function policy(int $maxWaitMs): WaitPolicy
    {
        return new WaitPolicy(maxWait: Duration::millis($maxWaitMs), pollInterval: Duration::millis(50), pollJitter: 0.0);
    }

    private function hold(int $slots, int $leaseMs = 60_000): void
    {
        for ($i = 0; $i < $slots; ++$i) {
            $this->store->inner->acquire('svc', new AdmissionRequest(initialLimit: 100, lease: Duration::millis($leaseMs)));
        }
    }

    private function pass(Duration $slept): void
    {
        $this->clock->advance($slept->toMicros());
        $this->time->advanceNs($slept->toMicros() * 1_000);
    }

    /** @return list<int> */
    private function sleptMs(): array
    {
        return array_map(static fn(Duration $d): int => $d->toMillis(), $this->sleeper->slept());
    }

    private function assertRejected(AdaptiveBulkhead $bulkhead, int $waitedMs): void
    {
        try {
            $bulkhead->call(static fn(): never => throw new \LogicException('must not run'));
            Assert::true(actual: false);
        } catch (BulkheadFullException $e) {
            Assert::same($e->waited?->toMillis(), $waitedMs);
        }
    }
}
