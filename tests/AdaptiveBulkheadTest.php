<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests;

use Rasuvaeff\Bulkhead\BulkheadFullException;
use Rasuvaeff\Bulkhead\InMemoryBulkheadStore;
use Rasuvaeff\ConcurrencyLimits\AdaptiveBulkhead;
use Rasuvaeff\ConcurrencyLimits\AimdLimit;
use Rasuvaeff\ConcurrencyLimits\InMemoryLimitStateStore;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\FakeClock;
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
    private InMemoryBulkheadStore $slots;
    private InMemoryLimitStateStore $states;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->clock = new FakeClock();
        $this->slots = new InMemoryBulkheadStore();
        $this->states = new InMemoryLimitStateStore();
    }

    public function returnsCallbackResultAndReleasesSlot(): void
    {
        $bulkhead = $this->bulkhead();

        Assert::same($bulkhead->call(static fn(): int => 42), 42);
        Assert::same($this->slots->activeCount('svc'), 0);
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
        $this->slots->tryAcquire('svc', 10, Duration::seconds(1));

        Assert::same($bulkhead->availableSlots(), 2);
    }

    public function availableSlotsNeverNegative(): void
    {
        $bulkhead = $this->bulkhead(initialLimit: 1);
        $this->slots->tryAcquire('svc', 10, Duration::seconds(1));
        $this->slots->tryAcquire('svc', 10, Duration::seconds(1));

        Assert::same($bulkhead->availableSlots(), 0);
    }

    public function rejectsWhenLimitIsTaken(): void
    {
        $bulkhead = $this->bulkhead(initialLimit: 1);
        $this->slots->tryAcquire('svc', 1, Duration::seconds(1));

        try {
            $bulkhead->call(static fn(): int => 1);
            Assert::true(actual: false);
        } catch (BulkheadFullException $e) {
            Assert::same($e->getMessage(), 'Bulkhead "svc" is full (max 1 concurrent)');
            Assert::same($e->maxConcurrent, 1);
            Assert::true($e->waited?->isZero() ?? false);
            Assert::same($e->lease?->toMicros(), self::LEASE_MICROS);
        }

        Assert::null($this->states->get('svc'));
    }

    public function releasesSlotWhenCallbackThrows(): void
    {
        $bulkhead = $this->bulkhead();

        try {
            $bulkhead->call(static fn(): never => throw new \RuntimeException('boom'));
        } catch (\RuntimeException $e) {
            Assert::same($e->getMessage(), 'boom');
        }

        Assert::same($this->slots->activeCount('svc'), 0);
    }

    public function successRecordsSampleWithRoundTripAndInflight(): void
    {
        $bulkhead = $this->bulkhead();
        $this->slots->tryAcquire('svc', 10, Duration::seconds(1));

        $bulkhead->call(fn(): null => $this->clock->advance(250));

        $window = $this->states->get('svc')?->window;
        Assert::same($window?->count, 1);
        Assert::same($window?->rttSumMicros, 250);
        Assert::same($window?->maxInflight, 2);
        Assert::false($window?->dropped ?? true);
        Assert::same($window?->startedAtMicros, $this->clock->now());
    }

    public function loneCallSeesInflightOfOneAndInstantCallZeroRoundTrip(): void
    {
        $this->bulkhead()->call(static fn(): int => 1);

        $window = $this->states->get('svc')?->window;
        Assert::same($window?->maxInflight, 1);
        Assert::same($window?->rttSumMicros, 0);
    }

    public function clockSteppingBackRecordsZeroRoundTrip(): void
    {
        $this->bulkhead()->call(fn(): null => $this->clock->advance(-500));

        Assert::same($this->states->get('svc')?->window->rttSumMicros, 0);
    }

    public function exceptionThatIsNotOverloadRecordsNothing(): void
    {
        $bulkhead = $this->bulkhead();

        $this->callThrowing($bulkhead, new \DomainException('invalid'));

        Assert::null($this->states->get('svc'));
    }

    public function overloadExceptionRecordsDroppedSample(): void
    {
        $bulkhead = $this->bulkhead(isDrop: static fn(\Throwable $e): bool => $e instanceof \RuntimeException);

        $this->callThrowing($bulkhead, new \RuntimeException('timeout'));

        Assert::true($this->states->get('svc')?->window->dropped ?? false);
    }

    public function callOutlivingLeaseCountsAsDropWithRealRoundTrip(): void
    {
        $bulkhead = $this->bulkhead();

        $bulkhead->call(fn(): null => $this->clock->advance(self::LEASE_MICROS));

        $window = $this->states->get('svc')?->window;
        Assert::true($window?->dropped ?? false);
        Assert::same($window?->rttSumMicros, self::LEASE_MICROS);
    }

    public function callJustUnderLeaseIsNotDropped(): void
    {
        $bulkhead = $this->bulkhead();

        $bulkhead->call(fn(): null => $this->clock->advance(self::LEASE_MICROS - 1));

        Assert::false($this->states->get('svc')?->window->dropped ?? true);
    }

    public function failingCallOutlivingLeaseCountsAsDrop(): void
    {
        $bulkhead = $this->bulkhead();

        $this->callThrowing($bulkhead, new \DomainException('late'), advance: self::LEASE_MICROS);

        Assert::true($this->states->get('svc')?->window->dropped ?? false);
    }

    public function dropsShrinkAndSaturationGrowsTheLimit(): void
    {
        $bulkhead = $this->bulkhead(initialLimit: 10, isDrop: static fn(\Throwable $e): bool => true, windowSize: 1);

        $this->callThrowing($bulkhead, new \RuntimeException('overload'));
        Assert::same($bulkhead->limit(), 9);

        $hold = [];
        for ($i = 0; $i < 5; ++$i) {
            $hold[] = $this->slots->tryAcquire('svc', 100, Duration::seconds(1));
        }
        $bulkhead->call(static fn(): int => 1);

        Assert::same($bulkhead->limit(), 10);
        Assert::same(count($hold), 5);
    }

    public function newLimitIsEnforcedOnNextCall(): void
    {
        $bulkhead = $this->bulkhead(initialLimit: 2, isDrop: static fn(\Throwable $e): bool => true, windowSize: 1);
        $this->callThrowing($bulkhead, new \RuntimeException('overload'));
        $this->slots->tryAcquire('svc', 10, Duration::seconds(1));

        Expect::exception(BulkheadFullException::class)->withMessage('Bulkhead "svc" is full (max 1 concurrent)');

        $bulkhead->call(static fn(): int => 1);
    }

    public function defaultClockMeasuresRealTime(): void
    {
        $bulkhead = new AdaptiveBulkhead(
            name: 'svc',
            algorithm: new AimdLimit(timeout: Duration::seconds(1)),
            slots: $this->slots,
            states: $this->states,
            lease: Duration::seconds(10),
        );

        $before = intdiv(hrtime(as_number: true), 1_000);
        $bulkhead->call(static fn(): int => 1);
        $after = intdiv(hrtime(as_number: true), 1_000);

        $window = $this->states->get('svc')?->window;
        Assert::same($window?->count, 1);
        Assert::true(($window?->startedAtMicros ?? 0) >= $before);
        Assert::true(($window?->startedAtMicros ?? PHP_INT_MAX) <= $after);
        Assert::false($window?->dropped ?? true);
    }

    public function defaultWindowWaitsForTenSamples(): void
    {
        $bulkhead = new AdaptiveBulkhead(
            name: 'svc',
            algorithm: new AimdLimit(timeout: Duration::seconds(1), initialLimit: 5),
            slots: $this->slots,
            states: $this->states,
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
        Assert::same($this->states->get('svc')?->window->count, 1);

        $this->slots->tryAcquire('svc', 1, Duration::seconds(1));
        Expect::exception(BulkheadFullException::class);

        $pipeline->call(static fn(): string => 'never');
    }

    #[DataProvider('invalidNameProvider')]
    public function rejectsInvalidName(string $name): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage(sprintf('Invalid limiter name "%s"', $name));

        new AdaptiveBulkhead(
            name: $name,
            algorithm: new AimdLimit(timeout: Duration::seconds(1)),
            slots: $this->slots,
            states: $this->states,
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
            slots: $this->slots,
            states: $this->states,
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
            slots: $this->slots,
            states: $this->states,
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
            Assert::same($this->slots->activeCount('svc'), 0);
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
    ): AdaptiveBulkhead {
        return new AdaptiveBulkhead(
            name: 'svc',
            algorithm: new AimdLimit(
                timeout: Duration::seconds(1),
                initialLimit: $initialLimit,
                minLimit: $minLimit,
                maxLimit: $maxLimit,
            ),
            slots: $this->slots,
            states: $this->states,
            lease: Duration::micros(self::LEASE_MICROS),
            window: new WindowPolicy(size: $windowSize, minDuration: Duration::zero()),
            isDrop: $isDrop,
            clock: $this->clock->now(...),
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
