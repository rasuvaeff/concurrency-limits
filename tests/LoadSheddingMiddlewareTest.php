<?php

declare(strict_types=1);

namespace Rasuvaeff\ConcurrencyLimits\Tests;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rasuvaeff\ConcurrencyLimits\AdaptiveBulkhead;
use Rasuvaeff\ConcurrencyLimits\AdmissionRequest;
use Rasuvaeff\ConcurrencyLimits\AimdLimit;
use Rasuvaeff\ConcurrencyLimits\InMemoryAdaptiveStore;
use Rasuvaeff\ConcurrencyLimits\LoadSheddingMiddleware;
use Rasuvaeff\Duration\Duration;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(LoadSheddingMiddleware::class)]
final class LoadSheddingMiddlewareTest
{
    public function passesTheRequestThroughWhileASlotIsFree(): void
    {
        $store = new InMemoryAdaptiveStore();
        $handler = $this->handler(static function () use ($store): ResponseInterface {
            Assert::same($store->activeCount('http'), 1);

            return new Response(503);
        });

        $response = $this->middleware($store, initialLimit: 1)->process(new ServerRequest('GET', '/'), $handler);

        Assert::same($response->getStatusCode(), 503);
        Assert::false($response->hasHeader('Retry-After'));
        Assert::same($store->activeCount('http'), 0);
    }

    public function answers503WithRetryAfterWhenFull(): void
    {
        $store = new InMemoryAdaptiveStore();
        $store->acquire('http', new AdmissionRequest(initialLimit: 1, lease: Duration::seconds(30)));
        $handler = $this->handler(static fn(): never => throw new \LogicException('must not run'));

        $response = $this->middleware($store, initialLimit: 1, retryAfter: 7)->process(new ServerRequest('GET', '/'), $handler);

        Assert::same($response->getStatusCode(), 503);
        Assert::same($response->getHeaderLine('Retry-After'), '7');
    }

    public function defaultRetryAfterIsOneSecond(): void
    {
        $store = new InMemoryAdaptiveStore();
        $store->acquire('http', new AdmissionRequest(initialLimit: 1, lease: Duration::seconds(30)));
        $middleware = new LoadSheddingMiddleware($this->bulkhead($store, 1), new Psr17Factory());

        $response = $middleware->process(new ServerRequest('GET', '/'), $this->handler(static fn(): ResponseInterface => new Response()));

        Assert::same($response->getHeaderLine('Retry-After'), '1');
    }

    public function aClosurePicksTheBulkheadPerRequest(): void
    {
        $store = new InMemoryAdaptiveStore();
        $bulkhead = $this->bulkhead($store, 2);
        $store->acquire('http', new AdmissionRequest(initialLimit: 2, lease: Duration::seconds(30)));
        $middleware = new LoadSheddingMiddleware(
            static fn(ServerRequestInterface $request): AdaptiveBulkhead => $request->getMethod() === 'GET' ? $bulkhead->withShare(percent: 50) : $bulkhead,
            new Psr17Factory(),
        );
        $handler = $this->handler(static fn(): ResponseInterface => new Response());

        Assert::same($middleware->process(new ServerRequest('GET', '/'), $handler)->getStatusCode(), 503);
        Assert::same($middleware->process(new ServerRequest('POST', '/'), $handler)->getStatusCode(), 200);
    }

    public function handlerExceptionsPropagate(): void
    {
        $handler = $this->handler(static fn(): never => throw new \RuntimeException('boom'));

        Expect::exception(\RuntimeException::class)->withMessage('boom');

        $this->middleware(new InMemoryAdaptiveStore(), initialLimit: 1)->process(new ServerRequest('GET', '/'), $handler);
    }

    public function acceptsZeroRetryAfter(): void
    {
        $store = new InMemoryAdaptiveStore();
        $store->acquire('http', new AdmissionRequest(initialLimit: 1, lease: Duration::seconds(30)));

        $response = $this->middleware($store, initialLimit: 1, retryAfter: 0)
            ->process(new ServerRequest('GET', '/'), $this->handler(static fn(): ResponseInterface => new Response()));

        Assert::same($response->getHeaderLine('Retry-After'), '0');
    }

    public function rejectsNegativeRetryAfter(): void
    {
        Expect::exception(\InvalidArgumentException::class)->withMessage('Retry after must be greater than or equal to 0');

        $this->middleware(new InMemoryAdaptiveStore(), initialLimit: 1, retryAfter: -1);
    }

    private function middleware(InMemoryAdaptiveStore $store, int $initialLimit, int $retryAfter = 1): LoadSheddingMiddleware
    {
        return new LoadSheddingMiddleware(
            bulkhead: $this->bulkhead($store, $initialLimit),
            responses: new Psr17Factory(),
            retryAfterSeconds: $retryAfter,
        );
    }

    private function bulkhead(InMemoryAdaptiveStore $store, int $initialLimit): AdaptiveBulkhead
    {
        return new AdaptiveBulkhead(
            name: 'http',
            algorithm: new AimdLimit(timeout: Duration::seconds(1), initialLimit: $initialLimit),
            store: $store,
            lease: Duration::seconds(30),
        );
    }

    /**
     * @param \Closure(): ResponseInterface $respond
     */
    private function handler(\Closure $respond): RequestHandlerInterface
    {
        return new readonly class ($respond) implements RequestHandlerInterface {
            /**
             * @param \Closure(): ResponseInterface $respond
             */
            public function __construct(private \Closure $respond) {}

            #[\Override]
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->respond)();
            }
        };
    }
}
