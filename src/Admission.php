<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

/**
 * The answer to {@see AdaptiveStore::acquire()}.
 *
 * @api
 */
final readonly class Admission
{
    /**
     * @param non-empty-string|null $token null when the call was rejected
     * @param positive-int $limit enforced limit at the moment of the decision
     * @param int<0, max> $inflight live slots including this one; 0 when rejected
     * @param positive-int $allowed the part of $limit this call could fill: its share
     */
    private function __construct(
        public ?string $token,
        public int $limit,
        public int $inflight,
        public int $allowed,
    ) {}

    /**
     * @param non-empty-string $token
     * @param positive-int $limit
     * @param positive-int $inflight
     * @param positive-int $allowed
     */
    public static function admitted(string $token, int $limit, int $inflight, int $allowed): self
    {
        return new self(token: $token, limit: $limit, inflight: $inflight, allowed: $allowed);
    }

    /**
     * @param positive-int $limit
     * @param positive-int $allowed
     */
    public static function rejected(int $limit, int $allowed): self
    {
        return new self(token: null, limit: $limit, inflight: 0, allowed: $allowed);
    }
}
