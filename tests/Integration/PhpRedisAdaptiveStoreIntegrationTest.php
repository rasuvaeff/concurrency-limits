<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests\Integration;

use Rasuvaeff\ConcurrencyLimits\AdaptiveStore;
use Rasuvaeff\ConcurrencyLimits\LimitEstimate;
use Rasuvaeff\ConcurrencyLimits\Redis\PhpRedisScriptRunner;
use Rasuvaeff\ConcurrencyLimits\RedisAdaptiveStore;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\AdaptiveStoreContract;
use Rasuvaeff\ConcurrencyLimits\Tests\Support\RedisClients;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;

/**
 * The contract again through ext-redis, whose replies differ from Predis
 * (nil arrives as false).
 */
#[Test]
#[Covers(PhpRedisScriptRunner::class)]
final class PhpRedisAdaptiveStoreIntegrationTest
{
    use AdaptiveStoreContract;

    private \Redis $client;
    private RedisAdaptiveStore $store;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->client = RedisClients::phpredis();
        // A prefix per test: Infection runs tests in parallel against one Redis.
        $this->store = new RedisAdaptiveStore(new PhpRedisScriptRunner($this->client), keyPrefix: 'it:' . bin2hex(random_bytes(6)) . ':');
    }

    public function nilBecomesNull(): void
    {
        Assert::null((new PhpRedisScriptRunner($this->client))->run("return redis.call('GET', KEYS[1])", ['it:missing:' . bin2hex(random_bytes(6))], []));
        Assert::same((new PhpRedisScriptRunner($this->client))->run("return {1, redis.call('GET', KEYS[1]), 2}", ['it:missing:' . bin2hex(random_bytes(6))], []), [1, null, 2]);
    }

    public function fallsBackToEvalAfterScriptFlush(): void
    {
        $this->store->publish('svc', 0, new LimitEstimate(limit: 4.0));
        $this->client->script('flush');

        Assert::same($this->store->limit('svc', 20), 4);
        Assert::null($this->client->getLastError());
    }

    public function anOldErrorOfTheApplicationIsNotTakenForOurs(): void
    {
        $key = 'it:text:' . bin2hex(random_bytes(6));
        $this->client->set($key, 'abc', 10);
        $this->client->incr($key);
        Assert::true($this->client->getLastError() !== null);

        Assert::same((new PhpRedisScriptRunner($this->client))->run('return 1', [], []), 1);

        $counter = 'it:counter:' . bin2hex(random_bytes(6));
        $script = "return redis.call('INCR', KEYS[1])";
        (new PhpRedisScriptRunner($this->client))->run($script, [$counter], []);
        $this->client->evalsha(sha1('never loaded'));
        Assert::same((new PhpRedisScriptRunner($this->client))->run($script, [$counter], []), 2);
        $this->client->del($counter);
    }

    public function scriptErrorsSurfaceAndAreCleared(): void
    {
        try {
            (new PhpRedisScriptRunner($this->client))->run("return redis.call('NOPE')", [], []);
            Assert::true(actual: false);
        } catch (\RuntimeException $e) {
            Assert::string($e->getMessage())->contains('Redis script failed:');
        }

        Assert::null($this->client->getLastError());
        Expect::exception(\RuntimeException::class);
        (new PhpRedisScriptRunner($this->client))->run("return redis.call('NOPE')", [], []);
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
