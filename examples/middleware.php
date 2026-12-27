<?php

declare(strict_types=1);

use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Rasuvaeff\ConcurrencyLimits\AdaptiveBulkhead;
use Rasuvaeff\ConcurrencyLimits\AdmissionRequest;
use Rasuvaeff\ConcurrencyLimits\AimdLimit;
use Rasuvaeff\ConcurrencyLimits\InMemoryAdaptiveStore;
use Rasuvaeff\ConcurrencyLimits\LoadSheddingMiddleware;
use Rasuvaeff\Duration\Duration;

require __DIR__ . '/../vendor/autoload.php';

$factory = new Psr17Factory();
$store = new InMemoryAdaptiveStore();
$middleware = new LoadSheddingMiddleware(
    new AdaptiveBulkhead(
        name: 'http',
        algorithm: new AimdLimit(timeout: Duration::millis(300), initialLimit: 2, minLimit: 2),
        store: $store,
        lease: Duration::seconds(30),
    ),
    $factory,
    retryAfterSeconds: 2,
);

$handler = new class ($factory) implements RequestHandlerInterface {
    public function __construct(
        private Psr17Factory $factory,
    ) {}

    #[\Override]
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->factory->createResponse(200);
    }
};

$request = $factory->createServerRequest('GET', '/');

$response = $middleware->process($request, $handler);
printf("free:  %d\n", $response->getStatusCode());

// Two requests still in flight (held directly in the store) fill the limit of 2.
$store->acquire('http', new AdmissionRequest(initialLimit: 2, lease: Duration::seconds(30)));
$store->acquire('http', new AdmissionRequest(initialLimit: 2, lease: Duration::seconds(30)));

$response = $middleware->process($request, $handler);
printf("full:  %d, Retry-After: %s\n", $response->getStatusCode(), $response->getHeaderLine('Retry-After'));
