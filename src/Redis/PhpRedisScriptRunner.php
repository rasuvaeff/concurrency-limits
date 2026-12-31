<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Redis;

/**
 * {@see RedisScriptRunner} over ext-redis. Tries `EVALSHA` first and falls back to
 * `EVAL` on `NOSCRIPT`.
 *
 * @api
 */
final readonly class PhpRedisScriptRunner implements RedisScriptRunner
{
    public function __construct(
        private \Redis $client,
    ) {}

    #[\Override]
    public function run(string $script, array $keys, array $args): mixed
    {
        $packed = [...$keys, ...$args];
        $numKeys = \count($keys);
        // phpredis keeps the last error of any command until it is cleared
        $this->client->clearLastError();

        return $this->checked(
            $this->client->evalsha(sha1($script), $packed, $numKeys),
            fn(): mixed => $this->client->eval($script, $packed, $numKeys),
        );
    }

    /**
     * @param (\Closure(): mixed)|null $onNoScript
     */
    private function checked(mixed $reply, ?\Closure $onNoScript = null): mixed
    {
        $error = $this->client->getLastError();

        if ($error !== null && $onNoScript instanceof \Closure && str_contains($error, 'NOSCRIPT')) {
            $this->client->clearLastError();

            return $this->checked($onNoScript());
        }

        if ($error !== null) {
            $this->client->clearLastError();

            throw new \RuntimeException(\sprintf('Redis script failed: %s', $error));
        }

        return self::normalize($reply);
    }

    /**
     * ext-redis reports a nil reply as false; Lua cannot return a real false.
     */
    private static function normalize(mixed $reply): mixed
    {
        if ($reply === false) {
            return null;
        }

        if (\is_array($reply)) {
            return array_map(self::normalize(...), $reply);
        }

        return $reply;
    }
}
