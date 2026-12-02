<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests\Support;

use Rasuvaeff\ConcurrencyLimits\Redis\RedisScriptRunner;

/**
 * Returns queued replies and records what it was asked to run.
 */
final class FakeScriptRunner implements RedisScriptRunner
{
    /** @var list<array{script: string, keys: list<string>, args: list<int|string>}> */
    public array $calls = [];

    /**
     * @param list<mixed> $replies
     */
    public function __construct(
        private array $replies = [],
    ) {}

    #[\Override]
    public function run(string $script, array $keys, array $args): mixed
    {
        $this->calls[] = ['script' => $script, 'keys' => $keys, 'args' => $args];

        return array_shift($this->replies);
    }
}
