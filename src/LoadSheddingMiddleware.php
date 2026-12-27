<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits;

use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rasuvaeff\Bulkhead\Bulkhead;
use Rasuvaeff\Bulkhead\BulkheadFullException;

/**
 * PSR-15 load shedding: runs the rest of the stack inside a {@see Bulkhead}
 * and answers `503 Service Unavailable` with `Retry-After` when it is full.
 *
 * Like Netflix's servlet filter, it looks at exceptions only: a handler that
 * returns a 5xx response is a successful call. Exceptions from the handler
 * propagate; the bulkhead's `isDrop` decides whether they signal overload.
 *
 * Needs `psr/http-server-middleware` and a PSR-17 response factory.
 *
 * @api
 */
final readonly class LoadSheddingMiddleware implements MiddlewareInterface
{
    /** @var \Closure(ServerRequestInterface): Bulkhead */
    private \Closure $choose;

    /**
     * @param Bulkhead|(\Closure(ServerRequestInterface): Bulkhead) $bulkhead a closure picks one per request,
     *        e.g. a {@see AdaptiveBulkhead::withShare()} for background traffic
     * @param int $retryAfterSeconds `Retry-After` value, ≥ 0
     */
    public function __construct(
        Bulkhead|\Closure $bulkhead,
        private ResponseFactoryInterface $responses,
        private int $retryAfterSeconds = 1,
    ) {
        if ($retryAfterSeconds < 0) {
            throw new \InvalidArgumentException('Retry after must be greater than or equal to 0');
        }

        $this->choose = $bulkhead instanceof Bulkhead
            ? static fn(ServerRequestInterface $request): Bulkhead => $bulkhead
            : $bulkhead;
    }

    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $bulkhead = ($this->choose)($request);

        try {
            return $bulkhead->call(static fn(): ResponseInterface => $handler->handle($request));
        } catch (BulkheadFullException) {
            return $this->responses
                ->createResponse(503)
                ->withHeader('Retry-After', (string) $this->retryAfterSeconds);
        }
    }
}
