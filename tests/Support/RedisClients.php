<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests\Support;

use Predis\Client;
use Testo\Assert;

final class RedisClients
{
    public static function predis(): Client
    {
        $host = getenv('REDIS_HOST');
        Assert::true(\is_string($host) && $host !== '', 'REDIS_HOST is required');
        $port = getenv('REDIS_PORT');

        return new Client([
            'host' => $host,
            'port' => \is_string($port) && $port !== '' ? (int) $port : 6379,
        ]);
    }

    public static function phpredis(): \Redis
    {
        $host = getenv('REDIS_HOST');
        Assert::true(\is_string($host) && $host !== '', 'REDIS_HOST is required');
        Assert::true(\extension_loaded('redis'), 'ext-redis is required');
        $port = getenv('REDIS_PORT');
        $redis = new \Redis();
        $redis->connect($host, \is_string($port) && $port !== '' ? (int) $port : 6379);

        return $redis;
    }
}
