<?php

declare(strict_types=1);

namespace KalprajSolutions\LaravelOnedriveFilesystem\Tests;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use KalprajSolutions\LaravelOnedriveFilesystem\OneDrive;
use KalprajSolutions\LaravelOnedriveFilesystem\OneDriveAdapter;
use KalprajSolutions\LaravelOnedriveFilesystem\OneDriveV1Adapter;

class OneDriveTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        Carbon::setTestNow('2026-01-01 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function tokenResponse(string $token, int $expiresIn = 3600): \GuzzleHttp\Psr7\Response
    {
        return $this->jsonResponse(200, [
            'token_type' => 'Bearer',
            'access_token' => $token,
            'expires_in' => $expiresIn,
        ]);
    }

    private function tokenCacheKey(string $clientId, string $tenantId, string $clientSecret): string
    {
        return 'graph_access_token_' . md5(
            $clientId . '|' . $tenantId . '|' . hash('sha256', $clientSecret)
        );
    }

    public function testTokenCacheStoresOnlyStringWithTtlAndIncludesClientSecret(): void
    {
        $client = $this->mockGraphClient([
            $this->tokenResponse('token-one', 3600),
            $this->tokenResponse('token-two', 3600),
        ]);

        $oneDrive = new OneDrive(
            'client-id',
            'tenant-id',
            'secret-a',
            'user-123',
            null,
            $client
        );

        $this->assertSame('token-one', $oneDrive->getAccessToken());

        $cacheKey = $this->tokenCacheKey('client-id', 'tenant-id', 'secret-a');
        $this->assertSame('token-one', Cache::get($cacheKey));

        $otherSecret = new OneDrive(
            'client-id',
            'tenant-id',
            'secret-b',
            'user-123',
            null,
            $client
        );

        $this->assertSame('token-two', $otherSecret->getAccessToken());
        $this->assertCount(2, $this->history);
    }

    public function testCachedTokenExpiresAfterTtl(): void
    {
        $client = $this->mockGraphClient([
            $this->tokenResponse('token-one', 3600),
            $this->tokenResponse('token-two', 3600),
        ]);

        $oneDrive = new OneDrive(
            'client-id',
            'tenant-id',
            'secret-a',
            'user-123',
            null,
            $client
        );

        $this->assertSame('token-one', $oneDrive->getAccessToken());
        $this->assertSame('token-one', $oneDrive->getAccessToken());
        $this->assertCount(1, $this->history);

        // The cache TTL is expires_in minus 60 seconds.
        Carbon::setTestNow(Carbon::now()->addSeconds(3541));

        $this->assertSame('token-two', $oneDrive->getAccessToken());
        $this->assertCount(2, $this->history);
    }

    public function testOldFormatCacheEntriesAreIgnored(): void
    {
        $legacyKey = 'graph_access_token' . md5('client-id' . 'tenant-id');
        Cache::put($legacyKey, [
            'access_token' => 'legacy-token',
            'expires_at' => Carbon::now()->addHour(),
        ], 3600);

        $newKey = $this->tokenCacheKey('client-id', 'tenant-id', 'secret-a');
        Cache::put($newKey, [
            'access_token' => 'array-token',
            'expires_at' => Carbon::now()->addHour(),
        ], 3600);

        $client = $this->mockGraphClient([
            $this->tokenResponse('fresh-token', 3600),
        ]);

        $oneDrive = new OneDrive(
            'client-id',
            'tenant-id',
            'secret-a',
            'user-123',
            null,
            $client
        );

        $this->assertSame('fresh-token', $oneDrive->getAccessToken());
        $this->assertSame('fresh-token', Cache::get($newKey));
        $this->assertCount(1, $this->history);
    }

    public function testTokenIsFetchedAgainPerRequestAfterExpiry(): void
    {
        $client = $this->mockGraphClient([
            $this->tokenResponse('token-one', 3600),
            $this->jsonResponse(200, ['id' => 'item-1', 'file' => []]),
            $this->tokenResponse('token-two', 3600),
            $this->jsonResponse(200, ['id' => 'item-1', 'file' => []]),
        ]);

        $oneDrive = new OneDrive(
            'client-id',
            'tenant-id',
            'secret-a',
            'user-123',
            null,
            $client
        );

        $this->assertTrue($oneDrive->getFilesystem()->has('file.txt'));

        Carbon::setTestNow(Carbon::now()->addSeconds(3541));

        $this->assertTrue($oneDrive->getFilesystem()->has('file.txt'));
        $this->assertCount(4, $this->history);

        $this->assertRequest(
            0,
            'POST',
            'https://login.microsoftonline.com/tenant-id/oauth2/v2.0/token'
        );

        $firstGraphRequest = $this->assertRequest(
            1,
            'GET',
            'https://graph.microsoft.com/v1.0/users/user-123/drive/root:/file.txt'
        );
        $this->assertSame('Bearer token-one', $firstGraphRequest->getHeaderLine('Authorization'));

        $this->assertRequest(
            2,
            'POST',
            'https://login.microsoftonline.com/tenant-id/oauth2/v2.0/token'
        );

        $secondGraphRequest = $this->assertRequest(
            3,
            'GET',
            'https://graph.microsoft.com/v1.0/users/user-123/drive/root:/file.txt'
        );
        $this->assertSame('Bearer token-two', $secondGraphRequest->getHeaderLine('Authorization'));
    }

    public function testServiceProviderRegistersSnakeAndCamelCaseConfig(): void
    {
        config()->set('filesystems.disks.onedrive_snake', [
            'driver' => 'onedrive',
            'client_id' => 'client-id',
            'tenant_id' => 'tenant-id',
            'client_secret' => 'secret',
            'user_id' => 'user-123',
            'base_path' => 'base',
        ]);

        config()->set('filesystems.disks.onedrive_camel', [
            'driver' => 'onedrive',
            'clientId' => 'client-id',
            'tenantId' => 'tenant-id',
            'clientSecret' => 'secret',
            'userId' => 'user-123',
            'basePath' => 'base',
        ]);

        $isFlysystem3 = interface_exists(\League\Flysystem\FilesystemAdapter::class);

        foreach (['onedrive_snake', 'onedrive_camel'] as $diskName) {
            $disk = Storage::disk($diskName);

            if ($isFlysystem3) {
                $adapter = $disk->getAdapter();
                $expected = OneDriveAdapter::class;
            } else {
                $adapter = $disk->getDriver()->getAdapter();
                $expected = OneDriveV1Adapter::class;
            }

            $this->assertInstanceOf($expected, $adapter);
        }

        if ($isFlysystem3) {
            $this->assertFalse(class_exists(OneDriveV1Adapter::class, false));
        } else {
            $this->assertFalse(class_exists(OneDriveAdapter::class, false));
        }
    }
}
