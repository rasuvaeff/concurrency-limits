<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests;

use Rasuvaeff\ConcurrencyLimits\AdmissionRequest;
use Rasuvaeff\ConcurrencyLimits\ClosedWindow;
use Rasuvaeff\ConcurrencyLimits\EstimateSnapshot;
use Rasuvaeff\ConcurrencyLimits\LimitEstimate;
use Rasuvaeff\ConcurrencyLimits\RedisAdaptiveStore;
use Rasuvaeff\ConcurrencyLimits\Sample;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\FakeScriptRunner;
use Rasuvaeff\ConcurrencyLimits\WindowPolicy;
use Rasuvaeff\Duration\Duration;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

/**
 * Argument packing and reply parsing against canned replies. The Lua itself
 * runs in tests/Integration against a real Redis.
 */
#[Test]
#[Covers(RedisAdaptiveStore::class)]
final class RedisAdaptiveStoreTest
{
    private const array ESTIMATE_FIELDS = ['2.7000000000000002', '1234', '7', '0.30000000000000004', '333.33333333333331', '10', '1000000000000000.5'];

    public function acquirePacksHashTaggedKeysAndParsesAdmission(): void
    {
        $runner = new FakeScriptRunner([[1, 5, 3]]);
        $admission = (new RedisAdaptiveStore($runner))->acquire('svc', new AdmissionRequest(initialLimit: 20, lease: Duration::millis(1_500), sharePercent: 70));

        Assert::same($runner->calls[0]['keys'], ['concurrency-limits:{svc}:slots', 'concurrency-limits:{svc}:state']);
        Assert::same(\array_slice($runner->calls[0]['args'], 0, 2), [20, 1_500_000]);
        Assert::same(\strlen((string) $runner->calls[0]['args'][2]), 32);
        Assert::same($admission->token, $runner->calls[0]['args'][2]);
        Assert::same($runner->calls[0]['args'][3], 70);
        Assert::same([$admission->limit, $admission->inflight, $admission->allowed], [5, 3, 3]);
        Assert::string($runner->calls[0]['script'])->contains("redis.call('ZADD', KEYS[1], now + tonumber(ARGV[2]), ARGV[3])");
    }

    public function releaseScriptKeepsStatementsOnSeparateLines(): void
    {
        $runner = new FakeScriptRunner([[0]]);
        (new RedisAdaptiveStore($runner))->release('svc', 'tok', null, new WindowPolicy());

        Assert::string($runner->calls[0]['script'])->contains("end\nlocal t = redis.call('TIME')");
    }

    public function acquireParsesRejection(): void
    {
        $admission = (new RedisAdaptiveStore(new FakeScriptRunner([[0, 4, 0]]), keyPrefix: 'p:'))->acquire('svc', new AdmissionRequest(initialLimit: 20, lease: Duration::seconds(1)));

        Assert::null($admission->token);
        Assert::same([$admission->limit, $admission->inflight], [4, 0]);
    }

    public function releaseWithoutSamplePacksPlaceholders(): void
    {
        $runner = new FakeScriptRunner([[0]]);

        Assert::null((new RedisAdaptiveStore($runner, keyPrefix: 'p:'))->release('svc', 'tok', null, new WindowPolicy()));
        Assert::same($runner->calls[0]['keys'], ['p:{svc}:slots', 'p:{svc}:state']);
        Assert::same($runner->calls[0]['args'], ['tok', 0, 0, 1, 0, 10, 1_000_000, 86_400_000]);
    }

    public function releasePacksTheSampleAndParsesTheClaimedWindow(): void
    {
        $runner = new FakeScriptRunner([[1, 4, 1_001, 6, 1, 3, ...self::ESTIMATE_FIELDS]]);
        $store = new RedisAdaptiveStore($runner, stateTtl: Duration::seconds(90));

        $closed = $store->release('svc', 'tok', new Sample(rttMicros: 250, inflight: 6, dropped: true), new WindowPolicy(size: 4, minDuration: Duration::millis(3)));

        Assert::same($runner->calls[0]['args'], ['tok', 1, 250, 6, 1, 4, 3_000, 90_000]);
        Assert::equals($closed, new ClosedWindow(
            aggregate: new Sample(rttMicros: 250, inflight: 6, dropped: true),
            basis: new EstimateSnapshot(estimate: $this->estimate(), version: 3),
        ));
    }

    public function releaseOfCleanSampleSendsNotDropped(): void
    {
        $runner = new FakeScriptRunner([[1, 1, 10, 1, 0, 0, '', '', '', '', '', '', '']]);

        $closed = (new RedisAdaptiveStore($runner))->release('svc', 'tok', new Sample(rttMicros: 10, inflight: 1), new WindowPolicy(size: 1));

        Assert::same($runner->calls[0]['args'][4], 0);
        Assert::equals($closed, new ClosedWindow(
            aggregate: new Sample(rttMicros: 10, inflight: 1),
            basis: new EstimateSnapshot(estimate: null, version: 0),
        ));
    }

    public function publishSendsRoundTripFloatsAndTheEnforcedLimit(): void
    {
        $runner = new FakeScriptRunner([[1]]);

        Assert::null((new RedisAdaptiveStore($runner))->publish('svc', 3, $this->estimate()));
        Assert::same($runner->calls[0]['keys'], ['concurrency-limits:{svc}:state']);
        Assert::same($runner->calls[0]['args'], [3, 2, ...$this->packedFields(), 86_400_000]);
    }

    public function publishConflictParsesTheCurrentSnapshot(): void
    {
        $runner = new FakeScriptRunner([[0, 4, ...self::ESTIMATE_FIELDS]]);

        Assert::equals(
            (new RedisAdaptiveStore($runner))->publish('svc', 3, new LimitEstimate(limit: 1.0)),
            new EstimateSnapshot(estimate: $this->estimate(), version: 4),
        );
    }

    public function limitAndActiveCountReadSingleIntegers(): void
    {
        $runner = new FakeScriptRunner([7, '3']);
        $store = new RedisAdaptiveStore($runner);

        Assert::same($store->limit('svc', 20), 7);
        Assert::same($store->activeCount('svc'), 3);
        Assert::same($runner->calls[0]['keys'], ['concurrency-limits:{svc}:state']);
        Assert::same($runner->calls[0]['args'], [20]);
        Assert::same($runner->calls[1]['keys'], ['concurrency-limits:{svc}:slots']);
        Assert::same($runner->calls[1]['args'], []);
    }

    public function numericStringRepliesAreAccepted(): void
    {
        $store = new RedisAdaptiveStore(new FakeScriptRunner(['7', '0', [1, '1', '1']]));

        Assert::same($store->limit('svc', 20), 7);
        Assert::same($store->activeCount('svc'), 0);
        Assert::same($store->acquire('svc', new AdmissionRequest(initialLimit: 20, lease: Duration::seconds(1)))->inflight, 1);
    }

    #[DataProvider('garbledLimitProvider')]
    public function rejectsGarbledScalars(mixed $reply): void
    {
        Expect::exception(\UnexpectedValueException::class)->withMessage('Unexpected Redis script reply');

        (new RedisAdaptiveStore(new FakeScriptRunner([$reply])))->limit('svc', 20);
    }

    public static function garbledLimitProvider(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'zero as string' => ['0'];
        yield 'negative string' => ['-1'];
        yield 'float' => [1.5];
        yield 'decimal string' => ['1.0'];
        yield 'padded string' => [' 1'];
        yield 'trailing newline' => ["1\n"];
        yield 'nil' => [null];
    }

    public function negativeCountIsGarbled(): void
    {
        Expect::exception(\UnexpectedValueException::class);

        (new RedisAdaptiveStore(new FakeScriptRunner([-1])))->activeCount('svc');
    }

    #[DataProvider('garbledFlagProvider')]
    public function rejectsGarbledFlags(mixed $flag): void
    {
        Expect::exception(\UnexpectedValueException::class)->withMessage('Unexpected Redis script reply');

        (new RedisAdaptiveStore(new FakeScriptRunner([[$flag]])))->release('svc', 'tok', null, new WindowPolicy());
    }

    public static function garbledFlagProvider(): iterable
    {
        yield 'two' => [2];
        yield 'string one' => ['1'];
        yield 'true' => [true];
        yield 'nil' => [null];
    }

    #[DataProvider('garbledEstimateProvider')]
    public function rejectsGarbledEstimateFields(int $field, mixed $value): void
    {
        $fields = self::ESTIMATE_FIELDS;
        $fields[$field] = $value;

        Expect::exception(\UnexpectedValueException::class)->withMessage('Unexpected Redis script reply');

        (new RedisAdaptiveStore(new FakeScriptRunner([[0, 4, ...$fields]])))->publish('svc', 3, new LimitEstimate(limit: 1.0));
    }

    public static function garbledEstimateProvider(): iterable
    {
        yield 'limit not numeric' => [0, 'x'];
        yield 'limit as integer reply' => [0, 3];
        yield 'jitter empty' => [3, ''];
        yield 'long rtt nil' => [4, null];
        yield 'long sum missing' => [6, null];
        yield 'baseline negative' => [1, '-5'];
        yield 'baseline empty' => [1, ''];
    }

    public function nilLimitFieldMeansNeverPublished(): void
    {
        Assert::equals(
            (new RedisAdaptiveStore(new FakeScriptRunner([[0, 0, null]])))->publish('svc', 3, new LimitEstimate(limit: 1.0)),
            new EstimateSnapshot(estimate: null, version: 0),
        );
    }

    public function stateTtlDownToOneMillisecondIsSent(): void
    {
        $runner = new FakeScriptRunner([[1]]);

        (new RedisAdaptiveStore($runner, stateTtl: Duration::millis(1)))->publish('svc', 0, new LimitEstimate(limit: 1.0));

        Assert::same($runner->calls[0]['args'][9], 1);
    }

    public function rejectsStateTtlBelowOneMillisecond(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('State TTL must be at least 1 millisecond');

        new RedisAdaptiveStore(new FakeScriptRunner(), stateTtl: Duration::micros(999));
    }

    #[DataProvider('unexpectedReplyProvider')]
    public function rejectsRepliesThatAreNotLists(mixed $reply): void
    {
        Expect::exception(\UnexpectedValueException::class)->withMessage('Unexpected Redis script reply');

        (new RedisAdaptiveStore(new FakeScriptRunner([$reply])))->acquire('svc', new AdmissionRequest(initialLimit: 20, lease: Duration::seconds(1)));
    }

    public static function unexpectedReplyProvider(): iterable
    {
        yield 'nil' => [null];
        yield 'integer' => [1];
        yield 'map' => [['ok' => 1]];
    }

    private function estimate(): LimitEstimate
    {
        return new LimitEstimate(
            limit: 2.7000000000000002,
            baselineRttMicros: 1_234,
            probeCount: 7,
            probeJitter: 0.1 + 0.2,
            longRttMicros: 1_000.0 / 3.0,
            longRttSamples: 10,
            longRttSumMicros: 1e15 + 0.5,
        );
    }

    /**
     * @return list<int|string>
     */
    private function packedFields(): array
    {
        return ['2.7000000000000002', 1_234, 7, '0.30000000000000004', '333.33333333333331', 10, '1000000000000000.5'];
    }
}
