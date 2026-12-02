<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

/**
 * Single-process {@see LimitStateStore}: tests, CLI tools and long-running
 * workers (RoadRunner, Swoole). Under PHP-FPM every request starts empty, so
 * the limit never adapts there — use a shared store instead.
 *
 * @api
 */
final class InMemoryLimitStateStore implements LimitStateStore
{
    /** @var array<non-empty-string, LimitState> */
    private array $states = [];

    #[\Override]
    public function get(string $name): ?LimitState
    {
        return $this->states[$name] ?? null;
    }

    #[\Override]
    public function update(string $name, \Closure $mutator): LimitState
    {
        return $this->states[$name] = $mutator($this->states[$name] ?? null);
    }
}
