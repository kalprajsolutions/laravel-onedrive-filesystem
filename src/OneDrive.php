<?php

declare(strict_types=1);

namespace KalprajSolutions\LaravelOnedriveFilesystem;

use GuzzleHttp\Client;
use Illuminate\Support\Facades\Cache;
use League\Flysystem\Filesystem;
use RuntimeException;

class OneDrive
{
    protected Filesystem $filesystem;

    protected Client $httpClient;

    protected GraphClient $graphClient;

    protected object $adapter;

    /**
     * Create a new OneDrive instance.
     */
    public function __construct(
        protected string $clientId,
        protected string $tenantId,
        protected string $clientSecret,
        protected string $userId,
        protected ?string $basePath = null,
        ?Client $httpClient = null
    ) {
        $this->httpClient = $httpClient ?? new Client();

        $this->graphClient = new GraphClient(
            $this->userId,
            function (): string {
                return $this->getAccessToken();
            },
            $this->basePath,
            $this->httpClient
        );

        if (interface_exists(\League\Flysystem\FilesystemAdapter::class)) {
            $this->adapter = new OneDriveAdapter('', $this->userId, $this->basePath, $this->graphClient);
        } else {
            $this->adapter = new OneDriveV1Adapter($this->graphClient);
        }

        $this->filesystem = new Filesystem($this->adapter);
    }

    /**
     * Get a cached access token or fetch a new one.
     */
    public function getAccessToken(): string
    {
        $cacheKey = $this->getTokenCacheKey();
        $cached = Cache::get($cacheKey);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $token = $this->fetchNewAccessToken();
        $expiresIn = isset($token['expires_in']) ? (int) $token['expires_in'] : 3599;
        $ttl = max(1, $expiresIn - 60);

        Cache::put($cacheKey, $token['access_token'], now()->addSeconds($ttl));

        return $token['access_token'];
    }

    /**
     * Build the cache key for the current credentials.
     */
    private function getTokenCacheKey(): string
    {
        return 'graph_access_token_' . md5(
            $this->clientId
            . '|' . $this->tenantId
            . '|' . hash('sha256', $this->clientSecret)
        );
    }

    /**
     * Fetch a new access token from Microsoft Graph.
     */
    protected function fetchNewAccessToken(): array
    {
        $response = $this->httpClient->post(
            "https://login.microsoftonline.com/{$this->tenantId}/oauth2/v2.0/token",
            [
                'form_params' => [
                    'grant_type' => 'client_credentials',
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret,
                    'scope' => 'https://graph.microsoft.com/.default',
                ],
            ]
        );

        $data = json_decode((string) $response->getBody(), true);

        if (! is_array($data) || ! isset($data['access_token']) || ! is_string($data['access_token'])) {
            throw new RuntimeException('Unable to fetch Microsoft Graph access token.');
        }

        return [
            'access_token' => $data['access_token'],
            'expires_in' => $data['expires_in'] ?? 3599,
        ];
    }

    /**
     * Get the underlying filesystem instance.
     */
    public function getFilesystem(): Filesystem
    {
        return $this->filesystem;
    }

    /**
     * Get the Flysystem adapter for the installed Flysystem version.
     */
    public function getFlysystemAdapter(): object
    {
        return $this->adapter;
    }

    /**
     * Get the Graph API client.
     */
    public function getGraphClient(): GraphClient
    {
        return $this->graphClient;
    }

    /**
     * Dynamically proxy method calls to the filesystem.
     */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->filesystem->$method(...$arguments);
    }
}
