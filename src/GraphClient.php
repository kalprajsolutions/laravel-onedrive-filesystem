<?php

declare(strict_types=1);

namespace KalprajSolutions\LaravelOnedriveFilesystem;

use Closure;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\StreamWrapper;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

class GraphClient
{
    private const BASE_URL = 'https://graph.microsoft.com/v1.0';

    /**
     * Microsoft Graph's simple "PUT .../content" endpoint only supports
     * files up to 4 MiB. Anything larger MUST go through an upload session.
     *
     * @see https://learn.microsoft.com/en-us/graph/api/driveitem-put-content
     */
    private const SIMPLE_UPLOAD_MAX_BYTES = 4 * 1024 * 1024;

    /**
     * Each upload-session fragment (except the last) must be a multiple of
     * 320 KiB, and the docs warn you may be throttled above 60 MiB per
     * request. 10 MiB is a safe multiple of 320 KiB well under that ceiling.
     *
     * @see https://learn.microsoft.com/en-us/graph/api/driveitem-createuploadsession
     */
    private const CHUNK_SIZE = 10 * 1024 * 1024;

    private const MAX_CHUNK_RETRIES = 5;

    private Closure $tokenProvider;

    private Client $httpClient;

    private ?Client $unauthenticatedHttpClient = null;

    private ?string $basePath;

    private int $copyTimeoutSeconds;

    private int $copyPollIntervalMilliseconds;

    /**
     * @param  callable(): string  $tokenProvider
     */
    public function __construct(
        private string $userId,
        callable $tokenProvider,
        ?string $basePath = null,
        ?Client $httpClient = null,
        int $copyTimeoutSeconds = 60,
        int $copyPollIntervalMilliseconds = 1000
    ) {
        $this->tokenProvider = Closure::fromCallable($tokenProvider);
        $this->basePath = $basePath;
        $this->httpClient = $httpClient ?? new Client();
        $this->copyTimeoutSeconds = $copyTimeoutSeconds;
        $this->copyPollIntervalMilliseconds = $copyPollIntervalMilliseconds;
    }

    /**
     * Get the metadata for an item.
     */
    public function getMetadata(string $path): array
    {
        $response = $this->request('GET', $this->getApiUrl($path));

        $this->ensureSuccessful($response, 'Failed to get metadata for ' . $path);

        return $this->decodeJson($response);
    }

    /**
     * Download a file's contents.
     */
    public function getContent(string $path): string
    {
        $response = $this->request('GET', $this->getApiUrl($path) . ':/content');

        $this->ensureSuccessful($response, 'Failed to read file ' . $path);

        return (string) $response->getBody();
    }

    /**
     * Stream a file's contents directly from the HTTP response.
     *
     * @return resource
     */
    public function getStream(string $path)
    {
        $response = $this->request('GET', $this->getApiUrl($path) . ':/content', [
            'stream' => true,
        ]);

        $this->ensureSuccessful($response, 'Failed to read file ' . $path);

        return StreamWrapper::getResource($response->getBody());
    }

    /**
     * Delete an item. A missing item is already deleted.
     */
    public function delete(string $path): void
    {
        $response = $this->request('DELETE', $this->getApiUrl($path));

        if ($response->getStatusCode() === 404) {
            return;
        }

        $this->ensureSuccessful($response, 'Failed to delete ' . $path);
    }

    /**
     * Create a directory.
     */
    public function createDirectory(string $path): void
    {
        [$parentPath, $name] = $this->splitDestination($path);

        $url = $parentPath === ''
            ? $this->baseDriveUrl() . '/root/children'
            : $this->baseDriveUrl() . '/root:/' . $this->encodePath($parentPath) . ':/children';

        $response = $this->request('POST', $url, [
            'json' => [
                'name' => $name,
                'folder' => new \stdClass(),
                '@microsoft.graph.conflictBehavior' => 'fail',
            ],
        ]);

        $this->ensureSuccessful($response, 'Failed to create directory ' . $path);
    }

    /**
     * List all children of a directory, following pagination links.
     */
    public function listChildren(string $path): array
    {
        $url = $this->getChildrenUrl($path);
        $items = [];

        while ($url !== null) {
            $response = $this->request('GET', $url);

            $this->ensureSuccessful($response, 'Failed to list contents of ' . $path);

            $data = $this->decodeJson($response);

            foreach (($data['value'] ?? []) as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }

            $nextLink = $data['@odata.nextLink'] ?? null;
            $url = is_string($nextLink) && $nextLink !== '' ? $nextLink : null;
        }

        return $items;
    }

    /**
     * Move an item, replacing any item with the same name at the destination.
     */
    public function move(string $source, string $destination): void
    {
        [$parentPath, $name] = $this->splitDestination($destination);

        $url = $this->getApiUrl($source) . '?@microsoft.graph.conflictBehavior=replace';

        $response = $this->request('PATCH', $url, [
            'json' => [
                'parentReference' => [
                    'path' => $this->getParentReferencePath($parentPath),
                ],
                'name' => $name,
            ],
        ]);

        $this->ensureSuccessful($response, 'Failed to move ' . $source . ' to ' . $destination);
    }

    /**
     * Copy an item asynchronously and wait for Graph's monitor URL to finish.
     */
    public function copy(string $source, string $destination): void
    {
        [$parentPath, $name] = $this->splitDestination($destination);

        $url = $this->getApiUrl($source) . ':/copy';

        $response = $this->request('POST', $url, [
            'json' => [
                'parentReference' => [
                    'path' => $this->getParentReferencePath($parentPath),
                ],
                'name' => $name,
            ],
        ]);

        $statusCode = $response->getStatusCode();

        if ($statusCode >= 400) {
            $this->ensureSuccessful($response, 'Failed to copy ' . $source . ' to ' . $destination);
        }

        if ($statusCode === 202) {
            $monitorUrl = trim($response->getHeaderLine('Location'));

            if ($monitorUrl === '') {
                throw new GraphException('Copy operation did not return a monitor URL.', $statusCode);
            }

            $this->pollCopyOperation($monitorUrl);
        }
    }

    /**
     * Upload a small file directly or a large file through an upload session.
     */
    public function upload(string $path, StreamInterface $stream, int $size): void
    {
        if ($size <= self::SIMPLE_UPLOAD_MAX_BYTES) {
            $this->simpleUpload($path, $stream);

            return;
        }

        $this->chunkedUpload($path, $stream, $size);
    }

    /**
     * Create an upload session and return its pre-authenticated URL.
     */
    public function createUploadSession(string $path): string
    {
        $response = $this->request('POST', $this->getApiUrl($path) . ':/createUploadSession', [
            'json' => [
                'item' => [
                    '@microsoft.graph.conflictBehavior' => 'replace',
                ],
            ],
        ]);

        $this->ensureSuccessful($response, 'Failed to create upload session for ' . $path);

        $json = $this->decodeJson($response);

        if (! isset($json['uploadUrl']) || ! is_string($json['uploadUrl'])) {
            throw new GraphException('Upload session URL not returned: ' . json_encode($json));
        }

        return $json['uploadUrl'];
    }

    /**
     * Get a sharing URL for an item.
     */
    public function getUrl(string $path): string
    {
        $metadata = $this->getMetadata($path);

        if (isset($metadata['id']) && is_string($metadata['id']) && $metadata['id'] !== '') {
            $url = $this->getItemUrl($metadata['id']) . '/createLink';

            $response = $this->request('POST', $url, [
                'json' => [
                    'type' => 'view',
                    'scope' => 'anonymous',
                ],
            ]);

            if ($response->getStatusCode() < 400) {
                $result = $this->decodeJson($response);

                if (isset($result['link']['webUrl']) && is_string($result['link']['webUrl'])) {
                    return $result['link']['webUrl'];
                }
            }
        }

        // Fallback: construct URL from path
        return "https://onedrive.live.com/view.aspx?resid={$this->userId}&path={$path}";
    }

    /**
     * Send an authenticated request to Microsoft Graph.
     */
    private function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $options['headers'] = array_merge(
            $options['headers'] ?? [],
            ['Authorization' => 'Bearer ' . ($this->tokenProvider)()]
        );
        $options['http_errors'] = false;

        try {
            return $this->httpClient->request($method, $url, $options);
        } catch (GuzzleException $e) {
            throw new GraphException('Graph API request failed: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Send a request without Graph authentication, using the same handler.
     */
    private function unauthenticatedClient(): Client
    {
        if ($this->unauthenticatedHttpClient === null) {
            $handler = $this->httpClient->getConfig('handler');
            $config = [
                'connect_timeout' => 15,
                'timeout' => 0,
            ];

            if ($handler !== null) {
                $config['handler'] = $handler;
            }

            $this->unauthenticatedHttpClient = new Client($config);
        }

        return $this->unauthenticatedHttpClient;
    }

    /**
     * Poll the pre-authenticated copy monitor URL until done, failed, or timed out.
     */
    private function pollCopyOperation(string $monitorUrl): void
    {
        $client = $this->unauthenticatedClient();
        $deadline = microtime(true) + $this->copyTimeoutSeconds;
        $sleepMicroseconds = max(0, $this->copyPollIntervalMilliseconds) * 1000;

        while (true) {
            try {
                $response = $client->get($monitorUrl, [
                    'http_errors' => false,
                    'allow_redirects' => false,
                ]);
            } catch (GuzzleException $e) {
                throw new GraphException('Copy monitoring failed: ' . $e->getMessage(), 0, $e);
            }

            $statusCode = $response->getStatusCode();
            $body = (string) $response->getBody();
            $data = json_decode($body, true);
            $operationStatus = is_array($data) && isset($data['status']) && is_string($data['status'])
                ? strtolower($data['status'])
                : null;

            if ($operationStatus === 'completed' || $operationStatus === 'succeeded') {
                return;
            }

            if ($operationStatus === 'failed' || $operationStatus === 'cancelled' || $operationStatus === 'canceled') {
                $message = $body;

                if (is_array($data) && isset($data['error']['message']) && is_string($data['error']['message'])) {
                    $message = $data['error']['message'];
                }

                if (is_array($data) && isset($data['error']['details']) && is_array($data['error']['details'])) {
                    $details = [];

                    foreach ($data['error']['details'] as $detail) {
                        if (is_array($detail) && isset($detail['message']) && is_string($detail['message'])) {
                            $details[] = $detail['message'];
                        }
                    }

                    if ($details !== []) {
                        $message .= ' (' . implode('; ', array_unique($details)) . ')';
                    }
                }

                throw new GraphException('Copy failed: ' . $message, $statusCode);
            }

            if ($statusCode >= 300 && $statusCode < 400) {
                return;
            }

            if ($statusCode >= 400) {
                throw new GraphException('Copy failed: ' . $body, $statusCode);
            }

            if ($statusCode === 200 && $operationStatus === null) {
                return;
            }

            if (microtime(true) >= $deadline) {
                throw new GraphException('Copy operation timed out.');
            }

            if ($sleepMicroseconds > 0) {
                usleep($sleepMicroseconds);
            }
        }
    }

    /**
     * Upload a small file (<= 4 MiB) in a single request.
     */
    private function simpleUpload(string $path, StreamInterface $stream): void
    {
        $response = $this->request('PUT', $this->getApiUrl($path) . ':/content', [
            'body' => $stream,
            'headers' => [
                'Content-Type' => 'application/octet-stream',
            ],
        ]);

        $this->ensureSuccessful($response, 'Failed to write file ' . $path);
    }

    /**
     * Upload a large file via a resumable upload session.
     */
    private function chunkedUpload(string $path, StreamInterface $stream, int $size): void
    {
        // A 300 MB+ upload over a slow link can easily exceed PHP's default
        // max_execution_time when run inside a normal web request/job.
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $uploadUrl = $this->createUploadSession($path);
        $client = $this->unauthenticatedClient();
        $offset = 0;

        while ($offset < $size) {
            $length = min(self::CHUNK_SIZE, $size - $offset);
            $chunk = $this->readExactly($stream, $length);
            $actualLength = strlen($chunk);

            if ($actualLength === 0) {
                throw new GraphException(
                    'Stream ended unexpectedly after ' . $offset . ' of ' . $size . ' bytes.'
                );
            }

            $end = $offset + $actualLength - 1;

            $this->putChunkWithRetries($client, $uploadUrl, $chunk, $offset, $end, $size, $path);

            $offset += $actualLength;
        }
    }

    /**
     * Read up to $length bytes from the stream, looping over short reads.
     */
    private function readExactly(StreamInterface $stream, int $length): string
    {
        $buffer = '';

        while (strlen($buffer) < $length && ! $stream->eof()) {
            $piece = $stream->read($length - strlen($buffer));

            if ($piece === '') {
                // Stream stalled without EOF; avoid spinning forever.
                break;
            }

            $buffer .= $piece;
        }

        return $buffer;
    }

    /**
     * PUT a single fragment, retrying transient failures before giving up.
     */
    private function putChunkWithRetries(
        Client $client,
        string $uploadUrl,
        string $chunk,
        int $offset,
        int $end,
        int $size,
        string $path
    ): void {
        $attempt = 0;

        while (true) {
            $response = null;
            $errorMessage = null;

            try {
                $response = $client->put($uploadUrl, [
                    'headers' => [
                        'Content-Length' => strlen($chunk),
                        'Content-Range' => "bytes {$offset}-{$end}/{$size}",
                    ],
                    'body' => $chunk,
                    'http_errors' => false,
                ]);
            } catch (GuzzleException $e) {
                $errorMessage = $e->getMessage();
            }

            if ($response !== null && in_array($response->getStatusCode(), [200, 201, 202], true)) {
                return;
            }

            $attempt++;

            if ($attempt > self::MAX_CHUNK_RETRIES) {
                $message = $response !== null
                    ? "Chunk upload failed with status {$response->getStatusCode()}: " . $response->getBody()->getContents()
                    : 'Chunk upload failed: ' . $errorMessage;

                throw new GraphException($message);
            }

            $this->waitBeforeRetry($response, $attempt);
        }
    }

    /**
     * Honor Microsoft's Retry-After header when present, otherwise back off.
     */
    private function waitBeforeRetry(?ResponseInterface $response, int $attempt): void
    {
        $retryAfter = $response !== null ? $response->getHeaderLine('Retry-After') : '';
        $seconds = is_numeric($retryAfter) ? (int) $retryAfter : min(30, $attempt * 2);

        sleep(max(1, $seconds));
    }

    /**
     * Throw a GraphException if the response status is an error.
     */
    private function ensureSuccessful(ResponseInterface $response, string $context): void
    {
        $statusCode = $response->getStatusCode();

        if ($statusCode >= 400) {
            throw new GraphException($context . ': ' . (string) $response->getBody(), $statusCode);
        }
    }

    /**
     * Decode a JSON response body.
     */
    private function decodeJson(ResponseInterface $response): array
    {
        $data = json_decode((string) $response->getBody(), true);

        return is_array($data) ? $data : [];
    }

    /**
     * Build the API URL for an item path.
     */
    private function getApiUrl(string $path): string
    {
        $path = $this->normalizePath($path);
        $rootUrl = $this->baseDriveUrl() . '/root';

        return $path === ''
            ? $rootUrl
            : $rootUrl . ':/' . $this->encodePath($path);
    }

    /**
     * Build the children URL for a directory path.
     */
    private function getChildrenUrl(string $path): string
    {
        $path = $this->normalizePath($path);
        $rootUrl = $this->baseDriveUrl() . '/root';

        return $path === ''
            ? $rootUrl . '/children'
            : $rootUrl . ':/' . $this->encodePath($path) . ':/children';
    }

    /**
     * Build the URL for an item addressed by ID.
     */
    private function getItemUrl(string $itemId): string
    {
        return $this->baseDriveUrl() . '/items/' . $itemId;
    }

    /**
     * Build the drive base URL for the configured user.
     */
    private function baseDriveUrl(): string
    {
        return self::BASE_URL . '/users/' . $this->userId . '/drive';
    }

    /**
     * Prefix a path with the configured base path.
     */
    private function normalizePath(string $path): string
    {
        $basePath = trim((string) $this->basePath, '/');
        $path = trim($path, '/');

        if ($basePath !== '') {
            $path = $path === '' ? $basePath : $basePath . '/' . $path;
        }

        return $path;
    }

    /**
     * Split a destination path into its parent path and item name.
     *
     * @return array{0: string, 1: string}
     */
    private function splitDestination(string $path): array
    {
        $path = $this->normalizePath($path);
        $parts = explode('/', $path);
        $name = (string) array_pop($parts);

        return [implode('/', $parts), $name];
    }

    /**
     * Percent-encode each URL path segment without touching separators.
     */
    private function encodePath(string $path): string
    {
        if ($path === '') {
            return '';
        }

        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /**
     * Build the path used in a parentReference payload.
     */
    private function getParentReferencePath(string $parentPath): string
    {
        $parentPath = trim($parentPath, '/');

        return $parentPath === ''
            ? '/drive/root:'
            : '/drive/root:/' . $parentPath;
    }
}
