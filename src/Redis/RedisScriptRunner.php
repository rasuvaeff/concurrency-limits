<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Redis;

/**
 * Runs a Lua script and returns the raw reply: integers as int, bulk strings as
 * string, arrays as list, nil as null.
 *
 * @api
 */
interface RedisScriptRunner
{
    /**
     * @param list<string> $keys
     * @param list<int|string> $args
     */
    public function run(string $script, array $keys, array $args): mixed;
}
