<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

use Rasuvaeff\ConcurrencyLimits\Internal\MonotonicClock;
use Rasuvaeff\ConcurrencyLimits\Internal\StoreRecord;
use Rasuvaeff\Duration\Duration;

/**
 * State shared by every PHP-FPM worker of one host: a limit per node, as
 * Netflix runs it. Each operation reads and writes the name's record under an
 * `apcu_add` spinlock (the same scheme as `ApcuBulkheadStore`). Window time is
 * `hrtime()`, which is monotonic system-wide on the host.
 *
 * Fail-closed: when the lock cannot be taken, acquire rejects, release leaves the
 * slot to expire with its lease and drops the sample, publish reports a conflict.
 *
 * @api
 */
final readonly class ApcuAdaptiveStore implements AdaptiveStore
{
    private const int LOCK_TTL_SECONDS = 1;

    /** @var \Closure(): int */
    private \Closure $clock;

    /** @var positive-int */
    private int $ttlSeconds;

    /**
     * @param int $lockMaxAttempts spin budget for the per-name lock (with $lockRetryMicros, ~100 ms by default)
     * @param int $lockRetryMicros pause between lock attempts
     * @param Duration|null $stateTtl how long an idle name keeps its state, ≥ 1 s (APCu counts whole seconds,
     *                               and 0 would mean forever); default 1 day
     * @param (\Closure(): int)|null $clock monotonic microseconds; default `hrtime()`
     */
    public function __construct(
        private string $keyPrefix = 'concurrency-limits:',
        private int $lockMaxAttempts = 100,
        private int $lockRetryMicros = 1_000,
        ?Duration $stateTtl = null,
        ?\Closure $clock = null,
    ) {
        if ($lockMaxAttempts < 1) {
            throw new \InvalidArgumentException('Lock max attempts must be greater than or equal to 1');
        }
        if ($lockRetryMicros < 1) {
            throw new \InvalidArgumentException('Lock retry micros must be greater than or equal to 1');
        }

        $seconds = intdiv(($stateTtl ?? Duration::days(1))->toMicros(), 1_000_000);
        if ($seconds < 1) {
            throw new \InvalidArgumentException('State TTL must be at least 1 second');
        }

        $this->ttlSeconds = $seconds;
        $this->clock = $clock ?? MonotonicClock::micros(...);
    }

    public static function isAvailable(): bool
    {
        return \extension_loaded('apcu') && apcu_enabled();
    }

    #[\Override]
    public function acquire(string $name, AdmissionRequest $request): Admission
    {
        if (!$this->lock($name)) {
            $limit = $this->read($name)->limit($request->initialLimit);

            return Admission::rejected(limit: $limit, allowed: $request->allowed($limit));
        }

        try {
            [$record, $admission] = $this->read($name)->acquire(
                request: $request,
                nowMicros: ($this->clock)(),
                token: bin2hex(random_bytes(16)),
            );
            $this->write($name, $record);

            return $admission;
        } finally {
            $this->unlock($name);
        }
    }

    #[\Override]
    public function release(string $name, string $token, ?Sample $sample, WindowPolicy $policy): ?ClosedWindow
    {
        if (!$this->lock($name)) {
            return null;
        }

        try {
            [$record, $closed] = $this->read($name)->release(
                token: $token,
                sample: $sample,
                policy: $policy,
                nowMicros: ($this->clock)(),
            );
            $this->write($name, $record);

            return $closed;
        } finally {
            $this->unlock($name);
        }
    }

    #[\Override]
    public function publish(string $name, int $expectedVersion, LimitEstimate $estimate): ?EstimateSnapshot
    {
        if (!$this->lock($name)) {
            return $this->read($name)->snapshot();
        }

        try {
            [$record, $conflict] = $this->read($name)->publish(expectedVersion: $expectedVersion, estimate: $estimate);
            $this->write($name, $record);

            return $conflict;
        } finally {
            $this->unlock($name);
        }
    }

    #[\Override]
    public function limit(string $name, int $initialLimit): int
    {
        return $this->read($name)->limit($initialLimit);
    }

    #[\Override]
    public function activeCount(string $name): int
    {
        return $this->read($name)->activeCount(($this->clock)());
    }

    private function read(string $name): StoreRecord
    {
        return $this->record(apcu_fetch($this->keyPrefix . 'state:' . $name));
    }

    private function record(mixed $stored): StoreRecord
    {
        return $stored instanceof StoreRecord ? $stored : new StoreRecord();
    }

    private function write(string $name, StoreRecord $record): void
    {
        apcu_store($this->keyPrefix . 'state:' . $name, $record, $this->ttlFor($record));
    }

    /**
     * The record holds the slots too: it must outlive the longest lease.
     */
    private function ttlFor(StoreRecord $record): int
    {
        $left = $record->slots === [] ? 0 : max($record->slots) - ($this->clock)();

        return max($this->ttlSeconds, intdiv(max(0, $left), 1_000_000) + 1);
    }

    private function lock(string $name): bool
    {
        for ($attempt = 0; $attempt < $this->lockMaxAttempts; ++$attempt) {
            if (apcu_add($this->keyPrefix . 'lock:' . $name, true, self::LOCK_TTL_SECONDS)) {
                return true;
            }

            usleep($this->lockRetryMicros);
        }

        return false;
    }

    private function unlock(string $name): void
    {
        apcu_delete($this->keyPrefix . 'lock:' . $name);
    }
}
