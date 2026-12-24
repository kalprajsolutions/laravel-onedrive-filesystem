<?php

declare(strict_types=1);

namespace KalprajSolutions\LaravelOnedriveFilesystem\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use KalprajSolutions\LaravelOnedriveFilesystem\GraphClient;
use Orchestra\Testbench\TestCase as OrchestraTestCase;
use Psr\Http\Message\RequestInterface;

abstract class TestCase extends OrchestraTestCase
{
    /**
     * @var array<int, array{request: RequestInterface, response: mixed, error: mixed}>
     */
    protected array $history = [];

    protected function getPackageProviders($app): array
    {
        return [
            \KalprajSolutions\LaravelOnedriveFilesystem\OneDriveServiceProvider::class,
        ];
    }

    /**
     * Create a Guzzle client backed by a mocked handler and keep its request history.
     *
     * @param  array<int, mixed>  $responses
     */
    protected function mockGraphClient(array $responses, array $options = []): Client
    {
        $this->history = [];

        $handler = new MockHandler($responses);
        $stack = HandlerStack::create($handler);
        $stack->push(Middleware::history($this->history));

        return new Client(array_merge([
            'handler' => $stack,
        ], $options));
    }

    /**
     * @param  array<int, mixed>  $responses
     */
    protected function makeGraphClient(
        array $responses,
        string $token = 'test-token',
        ?string $basePath = null,
        int $copyTimeoutSeconds = 60,
        int $copyPollIntervalMilliseconds = 0
    ): GraphClient {
        $client = $this->mockGraphClient($responses);

        return new GraphClient(
            'user-123',
            static function () use ($token): string {
                return $token;
            },
            $basePath,
            $client,
            $copyTimeoutSeconds,
            $copyPollIntervalMilliseconds
        );
    }

    protected function jsonResponse(int $status, array $data = [], array $headers = []): Response
    {
        return new Response($status, array_merge(['Content-Type' => 'application/json'], $headers), json_encode($data));
    }

    protected function textResponse(int $status, string $body = '', array $headers = []): Response
    {
        return new Response($status, $headers, $body);
    }

    protected function emptyResponse(int $status = 204, array $headers = []): Response
    {
        return new Response($status, $headers, '');
    }

    protected function requestAt(int $index): RequestInterface
    {
        $this->assertArrayHasKey($index, $this->history, "Expected request at index {$index}.");

        return $this->history[$index]['request'];
    }

    protected function lastRequest(): RequestInterface
    {
        $this->assertNotEmpty($this->history, 'Expected at least one HTTP request.');

        return $this->history[count($this->history) - 1]['request'];
    }

    protected function assertRequest(int $index, string $method, string $uri): RequestInterface
    {
        $request = $this->requestAt($index);

        $this->assertSame($method, $request->getMethod(), 'Unexpected HTTP method.');
        $this->assertSame($uri, (string) $request->getUri(), 'Unexpected request URI.');

        return $request;
    }

    protected function requestJson(RequestInterface $request): array
    {
        return json_decode((string) $request->getBody(), true) ?? [];
    }
}
