<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

use Rasuvaeff\ConcurrencyLimits\Redis\RedisScriptRunner;
use Rasuvaeff\Duration\Duration;

/**
 * One limit per name for the whole cluster. Two keys per name, hash-tagged for
 * Redis Cluster: a sorted set of slots (score = lease expiry) and a hash with
 * the estimate, its version and the open window. Every operation is one Lua
 * script, so a call costs two round trips (acquire, release) plus one publish
 * per closed window. Times are Redis `TIME` microseconds.
 *
 * Floats travel as strings end to end: Lua truncates a number in a reply to an
 * integer.
 *
 * @api
 */
final readonly class RedisAdaptiveStore implements AdaptiveStore
{
    private const string NOW = <<<'LUA'
        local t = redis.call('TIME')
        local now = tonumber(t[1]) * 1000000 + tonumber(t[2])
        LUA;

    private const string ACQUIRE = self::NOW . <<<'LUA'

        redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', now)
        local limit = tonumber(redis.call('HGET', KEYS[2], 'enforced')) or tonumber(ARGV[1])
        local live = redis.call('ZCARD', KEYS[1])
        -- AdmissionRequest::allowed(): the caller's share of the limit, at least 1.
        local share = limit * tonumber(ARGV[4])
        if live >= math.max(1, (share - share % 100) / 100) then
            return {0, limit, 0}
        end
        redis.call('ZADD', KEYS[1], now + tonumber(ARGV[2]), ARGV[3])
        local ttl = math.ceil(tonumber(ARGV[2]) / 1000)
        -- Never shrink the key TTL: a shorter lease must not expire longer-lease slots.
        if tonumber(redis.call('PTTL', KEYS[1])) < ttl then
            redis.call('PEXPIRE', KEYS[1], ttl)
        end
        return {1, limit, live + 1}
        LUA;

    private const string RELEASE = <<<'LUA'
        redis.call('ZREM', KEYS[1], ARGV[1])
        if ARGV[2] == '0' then
            return {0}
        end
        LUA . "\n" . self::NOW . <<<'LUA'

        local count = redis.call('HINCRBY', KEYS[2], 'wc', 1)
        local sum = redis.call('HINCRBY', KEYS[2], 'ws', ARGV[3])
        local peak = math.max(tonumber(redis.call('HGET', KEYS[2], 'wm')) or 0, tonumber(ARGV[4]))
        redis.call('HSET', KEYS[2], 'wm', peak)
        if ARGV[5] == '1' then
            redis.call('HSET', KEYS[2], 'wd', 1)
        end
        local started = tonumber(redis.call('HGET', KEYS[2], 'wt'))
        if count == 1 or not started then
            started = now
            redis.call('HSET', KEYS[2], 'wt', now)
        end
        redis.call('PEXPIRE', KEYS[2], ARGV[8])
        if count < tonumber(ARGV[6]) or now - started < tonumber(ARGV[7]) then
            return {0}
        end
        local dropped = redis.call('HGET', KEYS[2], 'wd') and 1 or 0
        redis.call('HDEL', KEYS[2], 'wc', 'ws', 'wm', 'wd', 'wt')
        local e = redis.call('HMGET', KEYS[2], 'v', 'l', 'b', 'pc', 'pj', 'lr', 'ls', 'lsum')
        return {1, count, sum, peak, dropped, e[1] or '0', e[2] or '', e[3] or '', e[4] or '', e[5] or '', e[6] or '', e[7] or '', e[8] or ''}
        LUA;

    private const string PUBLISH = <<<'LUA'
        local v = tonumber(redis.call('HGET', KEYS[1], 'v')) or 0
        if v ~= tonumber(ARGV[1]) then
            local e = redis.call('HMGET', KEYS[1], 'l', 'b', 'pc', 'pj', 'lr', 'ls', 'lsum')
            return {0, v, e[1] or '', e[2] or '', e[3] or '', e[4] or '', e[5] or '', e[6] or '', e[7] or ''}
        end
        redis.call('HSET', KEYS[1], 'v', v + 1, 'enforced', ARGV[2], 'l', ARGV[3], 'b', ARGV[4], 'pc', ARGV[5],
            'pj', ARGV[6], 'lr', ARGV[7], 'ls', ARGV[8], 'lsum', ARGV[9])
        redis.call('PEXPIRE', KEYS[1], ARGV[10])
        return {1}
        LUA;

    private const string LIMIT = <<<'LUA'
        return tonumber(redis.call('HGET', KEYS[1], 'enforced')) or tonumber(ARGV[1])
        LUA;

    private const string ACTIVE = self::NOW . <<<'LUA'

        redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', now)
        return redis.call('ZCARD', KEYS[1])
        LUA;

    /** @var positive-int */
    private int $stateTtlMillis;

    /**
     * @param Duration|null $stateTtl how long an idle name keeps its state, ≥ 1 ms; default 1 day
     */
    public function __construct(
        private RedisScriptRunner $runner,
        private string $keyPrefix = 'concurrency-limits:',
        ?Duration $stateTtl = null,
    ) {
        $millis = intdiv(($stateTtl ?? Duration::days(1))->toMicros(), 1_000);
        if ($millis < 1) {
            throw new \InvalidArgumentException('State TTL must be at least 1 millisecond');
        }

        $this->stateTtlMillis = $millis;
    }

    #[\Override]
    public function acquire(string $name, AdmissionRequest $request): Admission
    {
        $token = bin2hex(random_bytes(16));
        $reply = $this->list($this->runner->run(
            self::ACQUIRE,
            [$this->slotsKey($name), $this->stateKey($name)],
            [$request->initialLimit, $request->lease->toMicros(), $token, $request->sharePercent],
        ));
        $limit = $this->positive($reply[1] ?? null);
        $allowed = $request->allowed($limit);

        if ($this->flag($reply[0] ?? null)) {
            return Admission::admitted(token: $token, limit: $limit, inflight: $this->positive($reply[2] ?? null), allowed: $allowed);
        }

        return Admission::rejected(limit: $limit, allowed: $allowed);
    }

    #[\Override]
    public function release(string $name, string $token, ?Sample $sample, WindowPolicy $policy): ?ClosedWindow
    {
        $reply = $this->list($this->runner->run(
            self::RELEASE,
            [$this->slotsKey($name), $this->stateKey($name)],
            [
                $token,
                ...($sample instanceof \Rasuvaeff\ConcurrencyLimits\Sample ? [1, $sample->rttMicros, $sample->inflight, $sample->dropped ? 1 : 0] : [0, 0, 1, 0]),
                $policy->size,
                $policy->minDurationMicros,
                $this->stateTtlMillis,
            ],
        ));

        if (!$this->flag($reply[0] ?? null)) {
            return null;
        }

        $window = new SampleWindow(
            count: $this->positive($reply[1] ?? null),
            rttSumMicros: $this->count($reply[2] ?? null),
            maxInflight: $this->positive($reply[3] ?? null),
            dropped: $this->flag($reply[4] ?? null),
        );

        return new ClosedWindow(
            aggregate: $window->aggregate(),
            basis: new EstimateSnapshot(
                estimate: $this->estimate(\array_slice($reply, 6)),
                version: $this->count($reply[5] ?? null),
            ),
        );
    }

    #[\Override]
    public function publish(string $name, int $expectedVersion, LimitEstimate $estimate): ?EstimateSnapshot
    {
        $reply = $this->list($this->runner->run(
            self::PUBLISH,
            [$this->stateKey($name)],
            [
                $expectedVersion,
                $estimate->limit(),
                $this->float($estimate->limit),
                $estimate->baselineRttMicros,
                $estimate->probeCount,
                $this->float($estimate->probeJitter),
                $this->float($estimate->longRttMicros),
                $estimate->longRttSamples,
                $this->float($estimate->longRttSumMicros),
                $this->stateTtlMillis,
            ],
        ));

        if ($this->flag($reply[0] ?? null)) {
            return null;
        }

        return new EstimateSnapshot(
            estimate: $this->estimate(\array_slice($reply, 2)),
            version: $this->count($reply[1] ?? null),
        );
    }

    #[\Override]
    public function limit(string $name, int $initialLimit): int
    {
        return $this->positive($this->runner->run(self::LIMIT, [$this->stateKey($name)], [$initialLimit]));
    }

    #[\Override]
    public function activeCount(string $name): int
    {
        return $this->count($this->runner->run(self::ACTIVE, [$this->slotsKey($name)], []));
    }

    /**
     * @param list<mixed> $fields l, b, pc, pj, lr, ls, lsum; `l` empty = never published
     */
    private function estimate(array $fields): ?LimitEstimate
    {
        if (($fields[0] ?? '') === '') {
            return null;
        }

        return new LimitEstimate(
            limit: $this->number($fields[0]),
            baselineRttMicros: $this->count($fields[1] ?? null),
            probeCount: $this->count($fields[2] ?? null),
            probeJitter: $this->number($fields[3] ?? null),
            longRttMicros: $this->number($fields[4] ?? null),
            longRttSamples: $this->count($fields[5] ?? null),
            longRttSumMicros: $this->number($fields[6] ?? null),
        );
    }

    /**
     * Replies are checked, not coerced: a garbled reply must not quietly become
     * a limit of 1 or a version of 0.
     *
     * @return list<mixed>
     */
    private function list(mixed $reply): array
    {
        if (!\is_array($reply) || !array_is_list($reply)) {
            throw $this->unexpected();
        }

        return $reply;
    }

    private function flag(mixed $value): bool
    {
        return match ($value) {
            1 => true,
            0 => false,
            default => throw $this->unexpected(),
        };
    }

    /**
     * @return int<0, max>
     */
    private function count(mixed $value): int
    {
        if (\is_string($value) && preg_match('/^\d+\z/', $value) === 1) {
            $value = (int) $value;
        }

        if (!\is_int($value) || $value < 0) {
            throw $this->unexpected();
        }

        return $value;
    }

    /**
     * @return positive-int
     */
    private function positive(mixed $value): int
    {
        $count = $this->count($value);

        if ($count === 0) {
            throw $this->unexpected();
        }

        return $count;
    }

    private function number(mixed $value): float
    {
        if (!\is_string($value) || !is_numeric($value)) {
            throw $this->unexpected();
        }

        return (float) $value;
    }

    private function unexpected(): \UnexpectedValueException
    {
        return new \UnexpectedValueException('Unexpected Redis script reply');
    }

    /**
     * Round-trip precision: `(string) $float` keeps only `precision` (14) digits.
     */
    private function float(float $value): string
    {
        return \sprintf('%.17g', $value);
    }

    private function slotsKey(string $name): string
    {
        return $this->keyPrefix . '{' . $name . '}:slots';
    }

    private function stateKey(string $name): string
    {
        return $this->keyPrefix . '{' . $name . '}:state';
    }
}
