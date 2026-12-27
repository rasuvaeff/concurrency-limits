<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests;

use Rasuvaeff\ConcurrencyLimits\AdaptiveStore;
use Rasuvaeff\ConcurrencyLimits\Admission;
use Rasuvaeff\ConcurrencyLimits\AdmissionRequest;
use Rasuvaeff\ConcurrencyLimits\ClosedWindow;
use Rasuvaeff\ConcurrencyLimits\InMemoryAdaptiveStore;
use Rasuvaeff\ConcurrencyLimits\Internal\StoreRecord;
use Rasuvaeff\ConcurrencyLimits\Sample;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\AdaptiveStoreContract;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\FakeClock;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\StoreAction;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\StoreCommand;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\StoreCommandGenerators;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\StoreHarness;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\StoreModel;
use Rasuvaeff\ConcurrencyLimits\WindowPolicy;
use Rasuvaeff\Duration\Duration;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\PropertyTesting\StateMachine\CommandSequence;
use Rasuvaeff\PropertyTesting\StateMachine\StateMachine;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

#[Test]
#[Covers(InMemoryAdaptiveStore::class)]
#[Covers(StoreRecord::class)]
#[Covers(Admission::class)]
final class InMemoryAdaptiveStoreTest
{
    use AdaptiveStoreContract;

    private FakeClock $clock;
    private InMemoryAdaptiveStore $store;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->clock = new FakeClock();
        $this->store = new InMemoryAdaptiveStore(clock: $this->clock->now(...));
    }

    public function slotExpiresExactlyAtItsLease(): void
    {
        $this->store->acquire('svc', new AdmissionRequest(initialLimit: 1, lease: Duration::micros(100)));
        $this->clock->advance(99);
        Assert::same($this->store->activeCount('svc'), 1);

        $this->clock->advance(1);
        Assert::same($this->store->activeCount('svc'), 0);
    }

    public function windowClosesExactlyAtItsMinimumDuration(): void
    {
        $policy = new WindowPolicy(size: 1, minDuration: Duration::micros(100));
        $this->releaseWith($this->store, new Sample(rttMicros: 1, inflight: 1), $policy);
        $this->clock->advance(99);
        Assert::null($this->releaseWith($this->store, new Sample(rttMicros: 1, inflight: 1), $policy));

        $this->clock->advance(1);
        Assert::instanceOf($this->releaseWith($this->store, new Sample(rttMicros: 1, inflight: 1), $policy), ClosedWindow::class);
    }

    public function defaultClockIsMonotonicMicroseconds(): void
    {
        $store = new InMemoryAdaptiveStore();
        $store->acquire('svc', new AdmissionRequest(initialLimit: 1, lease: Duration::millis(2)));
        Assert::same($store->activeCount('svc'), 1);

        $until = hrtime(as_number: true) + 2_100_000;
        while (hrtime(as_number: true) < $until);

        Assert::same($store->activeCount('svc'), 0);
    }

    /**
     * Model-based: any sequence of acquire/release/advance/publish agrees with
     * {@see \Rasuvaeff\ConcurrencyLimits\Tests\Support\StoreModel}.
     */
    #[Property(runs: 200)]
    public function agreesWithTheModel(CommandSequence $sequence): void
    {
        $this->checkAgainstTheModel($sequence);

        $count = static fn(StoreAction $action): int => \count(array_filter(
            $sequence->commands,
            static fn(object $command): bool => $command instanceof StoreCommand && $command->action === $action,
        ));
        Classify::cover($count(StoreAction::Publish) > 0, 'publishes', 30.0);
        Classify::cover($count(StoreAction::Acquire) > 4, 'contends for slots', 20.0);
        Classify::cover($count(StoreAction::Advance) > 0, 'lets time pass', 30.0);
    }

    private function checkAgainstTheModel(CommandSequence $sequence): void
    {
        $harness = null;
        StateMachine::check($sequence, static function () use (&$harness): StoreHarness {
            $clock = new FakeClock();

            return $harness = new StoreHarness(store: new InMemoryAdaptiveStore(clock: $clock->now(...)), clock: $clock);
        });

        \assert($harness instanceof StoreHarness);
        $model = StoreCommandGenerators::finalModel($sequence);
        Assert::same($harness->store->activeCount(StoreHarness::NAME), \count($model->live()));
        Assert::same($harness->store->limit(StoreHarness::NAME, StoreModel::INITIAL_LIMIT), $model->enforced());
    }

    /** @return array<string, ArbitraryInterface> */
    public static function agreesWithTheModelGenerators(): array
    {
        return ['sequence' => StoreCommandGenerators::sequence(canAdvance: true, minDurationMicros: 1_000)];
    }

    /**
     * The same model under swarm testing: each sequence draws from a random
     * subset of the actions, so histories that never release, never publish or
     * never let time pass stop being rare. Kept apart from the property above,
     * whose coverage gates are calibrated against the uniform mix.
     */
    #[Property(runs: 300)]
    public function agreesWithTheModelWhenSomeActionsNeverHappen(CommandSequence $sequence): void
    {
        $this->checkAgainstTheModel($sequence);

        foreach (StoreAction::cases() as $action) {
            $used = array_filter(
                $sequence->commands,
                static fn(object $command): bool => $command instanceof StoreCommand && $command->action === $action,
            ) !== [];
            Classify::when(!$used, 'never ' . strtolower($action->name));
        }
    }

    /** @return array<string, ArbitraryInterface> */
    public static function agreesWithTheModelWhenSomeActionsNeverHappenGenerators(): array
    {
        return ['sequence' => StoreCommandGenerators::sequence(canAdvance: true, minDurationMicros: 1_000, swarm: true)];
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
