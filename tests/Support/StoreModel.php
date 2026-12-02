<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests\Support;

/**
 * What any {@see \Rasuvaeff\ConcurrencyLimits\AdaptiveStore} must hold for one
 * name: slots by handle (expiry in model time), the enforced limit, the version
 * and the open window.
 */
final readonly class StoreModel
{
    public const int INITIAL_LIMIT = 3;
    public const int WINDOW_SIZE = 3;

    /**
     * @param array<int, int> $slots handle => lease expiry
     */
    public function __construct(
        public bool $canAdvance,
        public int $minDurationMicros,
        public array $slots = [],
        public int $nextHandle = 0,
        public int $now = 0,
        public ?int $limit = null,
        public int $version = 0,
        public int $windowCount = 0,
        public ?int $windowStart = null,
    ) {}

    public function enforced(): int
    {
        return $this->limit ?? self::INITIAL_LIMIT;
    }

    /**
     * @return array<int, int>
     */
    public function live(): array
    {
        return array_filter($this->slots, fn(int $expiresAt): bool => $expiresAt > $this->now);
    }

    /**
     * @param array<int, int>|null $slots
     */
    public function with(
        ?array $slots = null,
        ?int $nextHandle = null,
        ?int $now = null,
        ?int $limit = null,
        ?int $version = null,
        ?int $windowCount = null,
        ?int $windowStart = null,
        bool $resetWindow = false,
    ): self {
        return new self(
            canAdvance: $this->canAdvance,
            minDurationMicros: $this->minDurationMicros,
            slots: $slots ?? $this->slots,
            nextHandle: $nextHandle ?? $this->nextHandle,
            now: $now ?? $this->now,
            limit: $limit ?? $this->limit,
            version: $version ?? $this->version,
            windowCount: $resetWindow ? 0 : ($windowCount ?? $this->windowCount),
            windowStart: $resetWindow ? null : ($windowStart ?? $this->windowStart),
        );
    }
}
