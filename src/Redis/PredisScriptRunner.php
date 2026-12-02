<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Redis;

use Predis\ClientInterface;
use Predis\Response\ServerException;

/**
 * {@see RedisScriptRunner} over predis/predis. Tries `EVALSHA` first and falls
 * back to `EVAL` on `NOSCRIPT`.
 *
 * @api
 */
final readonly class PredisScriptRunner implements RedisScriptRunner
{
    public function __construct(
        private ClientInterface $client,
    ) {}

    #[\Override]
    public function run(string $script, array $keys, array $args): mixed
    {
        try {
            return $this->client->executeCommand(
                $this->client->createCommand('EVALSHA', [sha1($script), \count($keys), ...$keys, ...$args]),
            );
        } catch (ServerException $e) {
            if ($e->getErrorType() !== 'NOSCRIPT') {
                throw $e;
            }

            return $this->client->executeCommand(
                $this->client->createCommand('EVAL', [$script, \count($keys), ...$keys, ...$args]),
            );
        }
    }
}
