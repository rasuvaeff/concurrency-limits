<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests;

use Rasuvaeff\Bulkhead\BulkheadFullException;
use Rasuvaeff\ConcurrencyLimits\AdaptiveBulkhead;
use Rasuvaeff\ConcurrencyLimits\AimdLimit;
use Rasuvaeff\ConcurrencyLimits\LimitEstimate;
use Rasuvaeff\ConcurrencyLimits\Sample;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\FailingReleaseStore;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\FakeClock;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\RecordingObserver;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\RecordingStore;
use Rasuvaeff\ConcurrencyLimits\WindowPolicy;
use Rasuvaeff\Duration\Duration;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\Resilience\Pipeline;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
#[Covers(AdaptiveBulkhead::class)]
final class AdaptiveBulkheadTest
{
    private const int LEASE_MICROS = 10_000_000;

    private FakeClock $clock;
    private RecordingStore $store;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->clock = new FakeClock();
        $this->store = new RecordingStore($this->clock);
    }

    public function returnsCallbackResultAndReleasesSlot(): void
    {
        $bulkhead = $this->bulkhead();

        Assert::same($bulkhead->call(static fn(): int => 42), 42);
        Assert::same($this->store->activeCount('svc'), 0);
        Assert::same($bulkhead->name(), 'svc');
    }

    public function startsAtAlgorithmInitialLimit(): void
    {
        $bulkhead = $this->bulkhead(initialLimit: 3);

        Assert::same($bulkhead->limit(), 3);
        Assert::same($bulkhead->availableSlots(), 3);
    }

    public function availableSlotsSubtractsHeldSlots(): void
    {
        $bulkhead = $this->bulkhead(initialLimit: 3);
        $this->store->hold(initialLimit: 10);

        Assert::same($bulkhead->availableSlots(), 2);
    }

    public function availableSlotsNeverNegative(): void
    {
        $bulkhead = $this->bulkhead(initialLimit: 1);
        $this->store->hold(initialLimit: 10);
        $this->store->hold(initialLimit: 10);

        Assert::same($bulkhead->availableSlots(), 0);
    }

    public function rejectsWhenLimitIsTaken(): void
    {
        $bulkhead = $this->bulkhead(initialLimit: 1);
        $this->store->hold(initialLimit: 1);

        try {
            $bulkhead->call(static fn(): int => 1);
            Assert::true(actual: false);
        } catch (BulkheadFullException $e) {
            Assert::same($e->getMessage(), 'Bulkhead "svc" is full (max 1 concurrent)');
            Assert::same($e->maxConcurrent, 1);
            Assert::true($e->waited?->isZero() ?? false);
            Assert::same($e->lease?->toMicros(), self::LEASE_MICROS);
        }

        Assert::same($this->store->released, []);
    }

    public function releasesSlotWhenCallbackThrows(): void
    {
        $bulkhead = $this->bulkhead();

        try {
            $bulkhead->call(static fn(): never => throw new \RuntimeException('boom'));
        } catch (\RuntimeException $e) {
            Assert::same($e->getMessage(), 'boom');
        }

        Assert::same($this->store->activeCount('svc'), 0);
    }

    public function theExceptionOfTheCallbackSurvivesAFailedRelease(): void
    {
        $bulkhead = new AdaptiveBulkhead(name: 'svc', algorithm: new AimdLimit(timeout: Duration::seconds(5), initialLimit: 2), store: new FailingReleaseStore($this->store), lease: Duration::micros(self::LEASE_MICROS), clock: $this->clock->now(...));
        $declined = new \DomainException('card declined');
        $thrown = null;

        try {
            $bulkhead->call(static fn(): never => throw $declined);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        Assert::same($thrown, $declined);
        Assert::same($thrown?->getPrevious()?->getMessage(), 'connection lost');
    }

    public function aThrowingIsDropNeitherLeaksTheSlotNorHidesTheException(): void
    {
        $bulkhead = new AdaptiveBulkhead(name: 'svc', algorithm: new AimdLimit(timeout: Duration::seconds(5), initialLimit: 2), store: $this->store, lease: Duration::micros(self::LEASE_MICROS), isDrop: static fn(\RuntimeException $e): bool => true, clock: $this->clock->now(...));
        $declined = new \DomainException('card declined');
        $thrown = null;

        try {
            $bulkhead->call(static fn(): never => throw $declined);
        } catch (\Throwable $e) {
            $thrown = $e;
        }

        Assert::same($thrown, $declined);
        Assert::instanceOf($thrown?->getPrevious(), \TypeError::class);
        Assert::same($this->store->activeCount('svc'), 0);
    }

    public function successRecordsSampleWithRoundTripAndInflight(): void
    {
        $bulkhead = $this->bulkhead();
        $this->store->hold(initialLimit: 10);

        $bulkhead->call(fn(): null => $this->clock->advance(250));

        Assert::equals($this->store->released, [new Sample(rttMicros: 250, inflight: 2)]);
    }

    public function loneCallSeesInflightOfOneAndInstantCallZeroRoundTrip(): void
    {
        $this->bulkhead()->call(static fn(): int => 1);

        Assert::equals($this->store->released, [new Sample(rttMicros: 0, inflight: 1)]);
    }

    public function clockSteppingBackRecordsZeroRoundTrip(): void
    {
        $this->bulkhead()->call(fn(): null => $this->clock->advance(-500));

        Assert::equals($this->store->released, [new Sample(rttMicros: 0, inflight: 1)]);
    }

    public function exceptionThatIsNotOverloadRecordsNothing(): void
    {
        $bulkhead = $this->bulkhead();

        $this->callThrowing($bulkhead, new \DomainException('invalid'));

        Assert::same($this->store->released, [null]);
        Assert::same($this->store->activeCount('svc'), 0);
    }

    public function overloadExceptionRecordsDroppedSample(): void
    {
        $bulkhead = $this->bulkhead(isDrop: static fn(\Throwable $e): bool => $e instanceof \RuntimeException);

        $this->callThrowing($bulkhead, new \RuntimeException('timeout'), advance: 30);

        Assert::equals($this->store->released, [new Sample(rttMicros: 30, inflight: 1, dropped: true)]);
    }

    public function callOutlivingLeaseCountsAsDropWithRealRoundTrip(): void
    {
        $bulkhead = $this->bulkhead();

        $bulkhead->call(fn(): null => $this->clock->advance(self::LEASE_MICROS));

        Assert::equals($this->store->released, [new Sample(rttMicros: self::LEASE_MICROS, inflight: 1, dropped: true)]);
    }

    public function callJustUnderLeaseIsNotDropped(): void
    {
        $bulkhead = $this->bulkhead();

        $bulkhead->call(fn(): null => $this->clock->advance(self::LEASE_MICROS - 1));

        Assert::equals($this->store->released, [new Sample(rttMicros: self::LEASE_MICROS - 1, inflight: 1)]);
    }

    public function failingCallOutlivingLeaseCountsAsDrop(): void
    {
        $bulkhead = $this->bulkhead();

        $this->callThrowing($bulkhead, new \DomainException('late'), advance: self::LEASE_MICROS);

        Assert::equals($this->store->released, [new Sample(rttMicros: self::LEASE_MICROS, inflight: 1, dropped: true)]);
    }

    public function dropsShrinkAndSaturationGrowsTheLimit(): void
    {
        $bulkhead = $this->bulkhead(initialLimit: 10, isDrop: static fn(\Throwable $e): bool => true, windowSize: 1);

        $this->callThrowing($bulkhead, new \RuntimeException('overload'));
        Assert::same($bulkhead->limit(), 9);

        for ($i = 0; $i < 5; ++$i) {
            $this->store->hold();
        }
        $bulkhead->call(static fn(): int => 1);

        Assert::same($bulkhead->limit(), 10);
    }

    public function newLimitIsEnforcedOnNextCall(): void
    {
        $bulkhead = $this->bulkhead(initialLimit: 2, isDrop: static fn(\Throwable $e): bool => true, windowSize: 1);
        $this->callThrowing($bulkhead, new \RuntimeException('overload'));
        $this->store->hold(initialLimit: 10);

        Expect::exception(BulkheadFullException::class)->withMessage('Bulkhead "svc" is full (max 1 concurrent)');

        $bulkhead->call(static fn(): int => 1);
    }

    public function defaultClockMeasuresRealTime(): void
    {
        $bulkhead = new AdaptiveBulkhead(
            name: 'svc',
            algorithm: new AimdLimit(timeout: Duration::seconds(1)),
            store: $this->store,
            lease: Duration::seconds(10),
        );

        $before = hrtime(as_number: true);
        $bulkhead->call(static function (): void {
            $until = hrtime(as_number: true) + 2_100_000;
            while (hrtime(as_number: true) < $until);
        });
        $elapsed = intdiv(hrtime(as_number: true) - $before, 1_000) + 1;

        $rtt = $this->store->released[0]?->rttMicros ?? -1;
        Assert::true($rtt >= 2_099, "round trip {$rtt}");
        Assert::true($rtt <= $elapsed, "round trip {$rtt} above {$elapsed}");
    }

    public function defaultWindowWaitsForTenSamples(): void
    {
        $bulkhead = new AdaptiveBulkhead(
            name: 'svc',
            algorithm: new AimdLimit(timeout: Duration::seconds(1), initialLimit: 5),
            store: $this->store,
            lease: Duration::seconds(10),
            isDrop: static fn(\Throwable $e): bool => true,
            clock: $this->clock->now(...),
        );

        for ($i = 0; $i < 9; ++$i) {
            $this->callThrowing($bulkhead, new \RuntimeException('overload'), advance: 200_000);
        }
        Assert::same($bulkhead->limit(), 5);

        $this->callThrowing($bulkhead, new \RuntimeException('overload'), advance: 200_000);
        Assert::same($bulkhead->limit(), 4);
    }

    public function plugsIntoResiliencePipeline(): void
    {
        $bulkhead = $this->bulkhead(initialLimit: 1);
        $pipeline = Pipeline::for('svc')->bulkhead($bulkhead)->build();

        Assert::same($pipeline->call(static fn(): string => 'ok'), 'ok');
        Assert::same(\count($this->store->released), 1);

        $this->store->hold(initialLimit: 1);
        Expect::exception(BulkheadFullException::class);

        $pipeline->call(static fn(): string => 'never');
    }

    public function observerHearsOnlyChangesOfTheEnforcedLimit(): void
    {
        $observer = new RecordingObserver();
        $bulkhead = $this->bulkhead(initialLimit: 10, isDrop: static fn(\Throwable $e): bool => true, windowSize: 1, observer: $observer);

        $this->callThrowing($bulkhead, new \RuntimeException('overload'));
        $bulkhead->call(static fn(): int => 1);

        Assert::same($observer->changes, [['svc', 10, 9]]);
        Assert::same(\count($this->store->published), 2);
    }

    public function lostPublishRaceIsReappliedToTheWinningEstimate(): void
    {
        $bulkhead = $this->bulkhead(initialLimit: 10, isDrop: static fn(\Throwable $e): bool => true, windowSize: 1);
        $this->store->conflictsToSimulate = 2;

        $this->callThrowing($bulkhead, new \RuntimeException('overload'));

        Assert::equals($this->store->published, [
            new LimitEstimate(limit: 9.0),
            new LimitEstimate(limit: 45.0),
            new LimitEstimate(limit: 45.0),
        ]);
        Assert::same($bulkhead->limit(), 45);
    }

    public function windowThatLosesEveryRaceIsDropped(): void
    {
        $observer = new RecordingObserver();
        $bulkhead = $this->bulkhead(initialLimit: 10, isDrop: static fn(\Throwable $e): bool => true, windowSize: 1, observer: $observer);
        $this->store->conflictsToSimulate = 3;

        $this->callThrowing($bulkhead, new \RuntimeException('overload'));

        Assert::same(\count($this->store->published), 3);
        Assert::same($bulkhead->limit(), 10);
        Assert::same($observer->changes, []);
    }

    #[DataProvider('invalidNameProvider')]
    public function rejectsInvalidName(string $name): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage(sprintf('Invalid limiter name "%s"', $name));

        new AdaptiveBulkhead(
            name: $name,
            algorithm: new AimdLimit(timeout: Duration::seconds(1)),
            store: $this->store,
            lease: Duration::seconds(1),
        );
    }

    public static function invalidNameProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'space' => ['a b'];
        yield 'trailing newline' => ["svc\n"];
    }

    public function acceptsEveryAllowedNameCharacter(): void
    {
        $bulkhead = new AdaptiveBulkhead(
            name: 'Az09_.:-',
            algorithm: new AimdLimit(timeout: Duration::seconds(1)),
            store: $this->store,
            lease: Duration::seconds(1),
        );

        Assert::same($bulkhead->name(), 'Az09_.:-');
    }

    public function rejectsZeroLease(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Lease must be greater than zero');

        new AdaptiveBulkhead(
            name: 'svc',
            algorithm: new AimdLimit(timeout: Duration::seconds(1)),
            store: $this->store,
            lease: Duration::zero(),
        );
    }

    /**
     * @param list<bool> $outcomes true = overload
     */
    #[Property(runs: 100)]
    public function limitStaysWithinAlgorithmBoundsForAnyCallSequence(array $outcomes): void
    {
        $this->setUp();
        $bulkhead = $this->bulkhead(initialLimit: 3, minLimit: 2, maxLimit: 5, isDrop: static fn(\Throwable $e): bool => true, windowSize: 1);

        foreach ($outcomes as $overload) {
            if ($overload) {
                $this->callThrowing($bulkhead, new \RuntimeException('overload'));
            } else {
                $bulkhead->call(static fn(): int => 1);
            }

            Assert::true($bulkhead->limit() >= 2 && $bulkhead->limit() <= 5);
            Assert::same($this->store->activeCount('svc'), 0);
        }
    }

    /** @return array<string, ArbitraryInterface> */
    public static function limitStaysWithinAlgorithmBoundsForAnyCallSequenceGenerators(): array
    {
        return ['outcomes' => Gen::arrayOf(Gen::bool(), maxSize: 40)];
    }

    /**
     * @param (\Closure(\Throwable): bool)|null $isDrop
     */
    private function bulkhead(
        int $initialLimit = 20,
        int $minLimit = 1,
        int $maxLimit = 200,
        ?\Closure $isDrop = null,
        int $windowSize = 100,
        ?RecordingObserver $observer = null,
    ): AdaptiveBulkhead {
        return new AdaptiveBulkhead(
            name: 'svc',
            algorithm: new AimdLimit(
                timeout: Duration::seconds(1),
                initialLimit: $initialLimit,
                minLimit: $minLimit,
                maxLimit: $maxLimit,
            ),
            store: $this->store,
            lease: Duration::micros(self::LEASE_MICROS),
            window: new WindowPolicy(size: $windowSize, minDuration: Duration::zero()),
            isDrop: $isDrop,
            clock: $this->clock->now(...),
            observer: $observer,
        );
    }

    private function callThrowing(AdaptiveBulkhead $bulkhead, \Throwable $error, int $advance = 0): void
    {
        try {
            $bulkhead->call(function () use ($error, $advance): never {
                $this->clock->advance($advance);

                throw $error;
            });
        } catch (\Throwable $caught) {
            Assert::same($caught, $error);
        }
    }
}
