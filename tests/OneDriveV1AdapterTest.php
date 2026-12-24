<?php

declare(strict_types=1);

namespace KalprajSolutions\LaravelOnedriveFilesystem\Tests;

use KalprajSolutions\LaravelOnedriveFilesystem\GraphClient;
use KalprajSolutions\LaravelOnedriveFilesystem\GraphException;
use KalprajSolutions\LaravelOnedriveFilesystem\OneDriveV1Adapter;
use League\Flysystem\Config;
use League\Flysystem\Filesystem;

class OneDriveV1AdapterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (interface_exists(\League\Flysystem\FilesystemAdapter::class)) {
            $this->markTestSkipped('Flysystem 1 adapter tests require league/flysystem ^1.1.');
        }
    }

    private function baseUrl(): string
    {
        return 'https://graph.microsoft.com/v1.0/users/user-123/drive';
    }

    private function makeAdapter(array $responses): OneDriveV1Adapter
    {
        $graph = $this->makeGraphClient($responses, 'test-token');

        return new OneDriveV1Adapter($graph);
    }

    public function testReadAndReadStream(): void
    {
        $adapter = $this->makeAdapter([
            $this->textResponse(200, 'hello world'),
            $this->textResponse(200, 'streamed'),
        ]);

        $read = $adapter->read('folder/file.txt');
        $this->assertSame('hello world', $read['contents']);
        $this->assertSame('file', $read['type']);

        $stream = $adapter->readStream('folder/file.txt');
        $this->assertSame('streamed', stream_get_contents($stream['stream']));

        $this->assertRequest(0, 'GET', $this->baseUrl() . '/root:/folder/file.txt:/content');
        $this->assertRequest(1, 'GET', $this->baseUrl() . '/root:/folder/file.txt:/content');
    }

    public function testWriteAndUpdate(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(201, ['id' => 'item-1']),
            $this->jsonResponse(201, ['id' => 'item-1']),
        ]);

        $result = $adapter->write('file.txt', 'contents', new Config());
        $this->assertSame('file', $result['type']);
        $this->assertSame('file.txt', $result['path']);

        $updated = $adapter->update('file.txt', 'new contents', new Config());
        $this->assertSame('file', $updated['type']);

        $this->assertRequest(0, 'PUT', $this->baseUrl() . '/root:/file.txt:/content');
        $this->assertRequest(1, 'PUT', $this->baseUrl() . '/root:/file.txt:/content');
    }

    public function testDeleteAndDeleteDirTreatNotFoundAsSuccess(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(404, ['error' => ['code' => 'itemNotFound']]),
            $this->jsonResponse(404, ['error' => ['code' => 'itemNotFound']]),
        ]);

        $this->assertTrue($adapter->delete('missing.txt'));
        $this->assertTrue($adapter->deleteDir('missing-folder'));

        $this->assertRequest(0, 'DELETE', $this->baseUrl() . '/root:/missing.txt');
        $this->assertRequest(1, 'DELETE', $this->baseUrl() . '/root:/missing-folder');
    }

    public function testListContentsFollowsNextLinkAndEncodesPath(): void
    {
        $nextLink = $this->baseUrl() . '/root:/folder%20name:/children?$skiptoken=page2';

        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, [
                'value' => [
                    [
                        'name' => 'Sub Folder',
                        'folder' => ['childCount' => 0],
                        'lastModifiedDateTime' => '2024-01-02T03:04:05Z',
                    ],
                ],
                '@odata.nextLink' => $nextLink,
            ]),
            $this->jsonResponse(200, [
                'value' => [
                    [
                        'name' => 'report.pdf',
                        'size' => 2048,
                        'file' => ['mimeType' => 'application/pdf'],
                    ],
                ],
            ]),
        ]);

        $contents = $adapter->listContents('folder name', false);

        $this->assertCount(2, $contents);
        $this->assertSame('dir', $contents[0]['type']);
        $this->assertSame('folder name/Sub Folder', $contents[0]['path']);
        $this->assertSame('file', $contents[1]['type']);
        $this->assertSame('folder name/report.pdf', $contents[1]['path']);
        $this->assertSame(2048, $contents[1]['size']);

        $this->assertRequest(0, 'GET', $this->baseUrl() . '/root:/folder%20name:/children');
        $this->assertRequest(1, 'GET', $nextLink);
    }

    public function testListContentsThrowsOnNonNotFoundApiError(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(500, ['error' => ['message' => 'boom']]),
        ]);

        $this->expectException(GraphException::class);

        $adapter->listContents('docs');
    }

    public function testMoveAndCopy(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, ['id' => 'item-1']),
            $this->emptyResponse(202, ['Location' => 'https://monitor.example/operations/1']),
            $this->jsonResponse(202, ['status' => 'completed']),
        ]);

        $this->assertTrue($adapter->rename('source.txt', 'folder/target.txt'));

        $this->assertRequest(
            0,
            'PATCH',
            $this->baseUrl() . '/root:/source.txt?@microsoft.graph.conflictBehavior=replace'
        );
        $this->assertSame(
            '/drive/root:/folder',
            $this->requestJson($this->requestAt(0))['parentReference']['path']
        );

        $this->assertTrue($adapter->copy('source.txt', 'folder/copy.txt'));

        $this->assertRequest(1, 'POST', $this->baseUrl() . '/root:/source.txt:/copy');
        $this->assertRequest(2, 'GET', 'https://monitor.example/operations/1');
    }

    public function testGetUrlThroughLaravelFilesystemAdapter(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, ['id' => 'item-1']),
            $this->jsonResponse(200, [
                'link' => ['webUrl' => 'https://onedrive.live.com/share/abc'],
            ]),
        ]);

        $filesystem = new Filesystem($adapter);
        $laravelAdapter = new \Illuminate\Filesystem\FilesystemAdapter($filesystem);

        $this->assertSame('https://onedrive.live.com/share/abc', $laravelAdapter->url('folder/file.txt'));

        $this->assertRequest(0, 'GET', $this->baseUrl() . '/root:/folder/file.txt');
        $this->assertRequest(1, 'POST', $this->baseUrl() . '/items/item-1/createLink');
    }
}
