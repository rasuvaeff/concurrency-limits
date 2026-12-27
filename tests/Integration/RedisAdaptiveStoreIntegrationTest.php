<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests\Integration;

use Predis\Client;
use Predis\Response\ServerException;
use Rasuvaeff\ConcurrencyLimits\AdaptiveBulkhead;
use Rasuvaeff\ConcurrencyLimits\AdaptiveStore;
use Rasuvaeff\ConcurrencyLimits\AdmissionRequest;
use Rasuvaeff\ConcurrencyLimits\AimdLimit;
use Rasuvaeff\ConcurrencyLimits\LimitEstimate;
use Rasuvaeff\ConcurrencyLimits\Redis\PredisScriptRunner;
use Rasuvaeff\ConcurrencyLimits\RedisAdaptiveStore;
use Rasuvaeff\ConcurrencyLimits\Sample;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\AdaptiveStoreContract;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\Forks;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\RedisClients;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\StoreCommandGenerators;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\StoreHarness;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\StoreModel;
use Rasuvaeff\ConcurrencyLimits\WaitPolicy;
use Rasuvaeff\ConcurrencyLimits\WindowPolicy;
use Rasuvaeff\Duration\Duration;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\PropertyTesting\StateMachine\CommandSequence;
use Rasuvaeff\PropertyTesting\StateMachine\StateMachine;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

/**
 * The Lua scripts against a real Redis (REDIS_HOST, REDIS_PORT). Fails without
 * one — an unavailable backend is "not checked", not "passed".
 */
#[Test]
#[Covers(RedisAdaptiveStore::class)]
#[Covers(PredisScriptRunner::class)]
final class RedisAdaptiveStoreIntegrationTest
{
    use AdaptiveStoreContract;

    private Client $client;
    private RedisAdaptiveStore $store;
    /** A prefix per test: Infection runs tests in parallel against one Redis. */
    private string $prefix;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->client = RedisClients::predis();
        $this->prefix = 'it:' . bin2hex(random_bytes(6)) . ':';
        $this->store = new RedisAdaptiveStore(new PredisScriptRunner($this->client), keyPrefix: $this->prefix);
    }

    public function keysAreHashTaggedAndCarryTtls(): void
    {
        $token = $this->store->acquire('svc', new AdmissionRequest(initialLimit: 2, lease: Duration::seconds(30)))->token ?? '';
        $this->store->release('svc', $token, new Sample(rttMicros: 1, inflight: 1), new WindowPolicy(size: 5));
        $this->store->acquire('svc', new AdmissionRequest(initialLimit: 2, lease: Duration::seconds(30)));

        $slotsTtl = (int) $this->client->pttl($this->prefix . '{svc}:slots');
        $stateTtl = (int) $this->client->pttl($this->prefix . '{svc}:state');
        Assert::true($slotsTtl > 29_000 && $slotsTtl <= 30_000, "slots ttl {$slotsTtl}");
        Assert::true($stateTtl > 86_000_000 && $stateTtl <= 86_400_000, "state ttl {$stateTtl}");
    }

    public function shorterLeaseNeverShrinksTheSlotsTtl(): void
    {
        $this->store->acquire('svc', new AdmissionRequest(initialLimit: 5, lease: Duration::seconds(30)));
        $this->store->acquire('svc', new AdmissionRequest(initialLimit: 5, lease: Duration::millis(100)));

        Assert::true((int) $this->client->pttl($this->prefix . '{svc}:slots') > 29_000);
    }

    public function fallsBackToEvalAfterScriptFlush(): void
    {
        $this->store->publish('svc', 0, new LimitEstimate(limit: 4.0));
        $this->client->script('FLUSH');

        Assert::same($this->store->limit('svc', 20), 4);
    }

    /**
     * A failing script must not be re-run through EVAL: whatever it wrote
     * before the error would be applied twice.
     */
    public function scriptErrorsOtherThanNoScriptPropagateWithoutRerun(): void
    {
        $runner = new PredisScriptRunner($this->client);
        $script = "redis.call('INCR', KEYS[1]) return redis.call('NOPE')";

        foreach ([1, 2] as $expected) {
            try {
                $runner->run($script, [$this->prefix . 'runs'], []);
                Assert::true(actual: false, message: 'script error swallowed');
            } catch (ServerException $e) {
                Assert::string($e->getMessage())->contains('Unknown Redis command');
            }

            Assert::same((int) $this->client->get($this->prefix . 'runs'), $expected);
        }
    }

    /**
     * The same model the in-memory store is checked against, with the clock
     * frozen (Redis keeps its own) and no minimum window duration.
     */
    #[Property(runs: 60)]
    public function agreesWithTheModel(CommandSequence $sequence): void
    {
        $store = new RedisAdaptiveStore(new PredisScriptRunner($this->client), keyPrefix: 'model:' . bin2hex(random_bytes(4)) . ':');

        StateMachine::check($sequence, static fn(): StoreHarness => new StoreHarness(store: $store));

        $model = StoreCommandGenerators::finalModel($sequence);
        Assert::same($store->activeCount(StoreHarness::NAME), \count($model->live()));
        Assert::same($store->limit(StoreHarness::NAME, StoreModel::INITIAL_LIMIT), $model->enforced());
    }

    /** @return array<string, ArbitraryInterface> */
    public static function agreesWithTheModelGenerators(): array
    {
        return ['sequence' => StoreCommandGenerators::sequence(canAdvance: false, minDurationMicros: 0)];
    }

    /**
     * The model check under swarm testing: each sequence draws from a random
     * subset of the actions (Redis sequences that never release or never publish).
     */
    #[Property(runs: 60)]
    public function agreesWithTheModelWhenSomeActionsNeverHappen(CommandSequence $sequence): void
    {
        $this->agreesWithTheModel($sequence);
    }

    /** @return array<string, ArbitraryInterface> */
    public static function agreesWithTheModelWhenSomeActionsNeverHappenGenerators(): array
    {
        return ['sequence' => StoreCommandGenerators::sequence(canAdvance: false, minDurationMicros: 0, swarm: true)];
    }

    /**
     * Eight workers on separate connections: the limit is never exceeded, no
     * sample is lost and every full window is claimed exactly once.
     */
    public function workersShareSlotsAndWindowsAtomically(): void
    {
        $policy = new WindowPolicy(size: 10, minDuration: Duration::zero());

        $prefix = $this->prefix;

        Forks::run(8, static function () use ($policy, $prefix): void {
            $client = RedisClients::predis();
            $store = new RedisAdaptiveStore(new PredisScriptRunner($client), keyPrefix: $prefix);
            for ($i = 0; $i < 150; ++$i) {
                $admission = $store->acquire('svc', new AdmissionRequest(initialLimit: 3, lease: Duration::seconds(30)));
                if ($admission->token === null) {
                    continue;
                }
                $client->incr($prefix . 'count:admitted');
                if ($client->incr($prefix . 'count:active') > 3) {
                    $client->incr($prefix . 'count:violations');
                }
                $client->decr($prefix . 'count:active');
                if ($store->release('svc', $admission->token, new Sample(rttMicros: 10, inflight: 1), $policy) instanceof \Rasuvaeff\ConcurrencyLimits\ClosedWindow) {
                    $client->incr($prefix . 'count:closed');
                }
            }
        });

        $admitted = (int) $this->client->get($prefix . 'count:admitted');
        Assert::same((int) $this->client->get($prefix . 'count:violations'), 0);
        Assert::true($admitted >= 150);
        Assert::same((int) $this->client->get($prefix . 'count:closed'), intdiv($admitted, 10));
        Assert::same($this->store->activeCount('svc'), 0);
    }

    /**
     * A worker killed with a slot in hand never releases it. A waiter gets in
     * once the lease runs out, not before.
     */
    public function aWaiterOutlastsAKilledHolder(): void
    {
        $prefix = $this->prefix;
        $pid = pcntl_fork();
        if ($pid === 0) {
            $store = new RedisAdaptiveStore(new PredisScriptRunner(RedisClients::predis()), keyPrefix: $prefix);
            $store->acquire('svc', new AdmissionRequest(initialLimit: 1, lease: Duration::millis(400)));
            posix_kill(posix_getpid(), \SIGKILL);
        }
        pcntl_waitpid($pid, $status);
        Assert::true(pcntl_wifsignaled($status), 'the holder was killed');
        Assert::same($this->store->activeCount('svc'), 1);

        $waited = null;
        $bulkhead = new AdaptiveBulkhead(
            name: 'svc',
            algorithm: new AimdLimit(timeout: Duration::seconds(1), initialLimit: 1),
            store: $this->store,
            lease: Duration::seconds(10),
            wait: new WaitPolicy(maxWait: Duration::seconds(5), pollInterval: Duration::millis(20)),
            onAccepted: static function (string $name, Duration $duration) use (&$waited): void {
                $waited = $duration->toMillis();
            },
        );

        Assert::same($bulkhead->call(static fn(): string => 'ok'), 'ok');
        Assert::true(\is_int($waited) && $waited > 0 && $waited < 2_000, 'waited ' . var_export($waited, return: true) . ' ms');
        Assert::same($this->store->activeCount('svc'), 0);
    }

    #[\Override]
    protected function store(): AdaptiveStore
    {
        return $this->store;
    }

    #[\Override]
    protected function wait(int $micros): void
    {
        usleep($micros);
    }
}
