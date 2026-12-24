<?php

declare(strict_types=1);

namespace KalprajSolutions\LaravelOnedriveFilesystem\Tests;

use KalprajSolutions\LaravelOnedriveFilesystem\OneDriveAdapter;
use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToWriteFile;

class OneDriveAdapterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! interface_exists(\League\Flysystem\FilesystemAdapter::class)) {
            $this->markTestSkipped('Flysystem 3 adapter tests require league/flysystem ^3.0.');
        }
    }

    private function makeAdapter(
        array $responses,
        ?string $basePath = null,
        int $copyTimeoutSeconds = 60
    ): OneDriveAdapter {
        $graph = $this->makeGraphClient($responses, 'test-token', $basePath, $copyTimeoutSeconds);

        return new OneDriveAdapter('test-token', 'user-123', $basePath, $graph);
    }

    private function baseUrl(): string
    {
        return 'https://graph.microsoft.com/v1.0/users/user-123/drive';
    }

    public function testWriteUploadsSmallFileContent(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(201, ['id' => 'item-1', 'name' => 'hello.txt']),
        ]);

        $adapter->write('folder/hello.txt', 'hello world', new Config());

        $request = $this->assertRequest(
            0,
            'PUT',
            $this->baseUrl() . '/root:/folder/hello.txt:/content'
        );

        $this->assertSame('hello world', (string) $request->getBody());
        $this->assertSame('Bearer test-token', $request->getHeaderLine('Authorization'));
        $this->assertSame('application/octet-stream', $request->getHeaderLine('Content-Type'));
    }

    public function testWriteStreamUploadsStreamContent(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(201, ['id' => 'item-1']),
        ]);

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, 'streamed content');
        rewind($stream);

        $adapter->writeStream('stream.txt', $stream, new Config());

        $request = $this->assertRequest(
            0,
            'PUT',
            $this->baseUrl() . '/root:/stream.txt:/content'
        );

        $this->assertSame('streamed content', (string) $request->getBody());
    }

    public function testWriteRejectsInvalidStream(): void
    {
        $adapter = $this->makeAdapter([]);

        $this->expectException(UnableToWriteFile::class);

        $adapter->writeStream('invalid.txt', 'not-a-resource', new Config());
    }

    public function testWriteThrowsOnApiError(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(500, ['error' => ['message' => 'boom']]),
        ]);

        try {
            $adapter->write('broken.txt', 'content', new Config());
            $this->fail('Expected UnableToWriteFile was not thrown.');
        } catch (UnableToWriteFile $exception) {
            $this->assertStringContainsString('boom', $exception->getMessage());
        }
    }

    public function testWriteUsesUploadSessionForLargeFiles(): void
    {
        $uploadUrl = 'https://upload.example/session/1';
        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, ['uploadUrl' => $uploadUrl]),
            $this->jsonResponse(201, ['id' => 'item-1', 'name' => 'large.bin']),
        ]);

        $contents = str_repeat('a', (4 * 1024 * 1024) + 1);
        $adapter->write('large.bin', $contents, new Config());

        $sessionRequest = $this->assertRequest(
            0,
            'POST',
            $this->baseUrl() . '/root:/large.bin:/createUploadSession'
        );
        $this->assertSame('Bearer test-token', $sessionRequest->getHeaderLine('Authorization'));
        $this->assertSame('replace', $this->requestJson($sessionRequest)['item']['@microsoft.graph.conflictBehavior']);

        $chunkRequest = $this->assertRequest(1, 'PUT', $uploadUrl);
        $this->assertFalse($chunkRequest->hasHeader('Authorization'));
        $this->assertSame('bytes 0-4194304/4194305', $chunkRequest->getHeaderLine('Content-Range'));
        $this->assertSame('4194305', $chunkRequest->getHeaderLine('Content-Length'));
    }

    public function testReadReturnsFileContents(): void
    {
        $adapter = $this->makeAdapter([
            $this->textResponse(200, 'file contents'),
        ]);

        $this->assertSame('file contents', $adapter->read('folder/file.txt'));

        $request = $this->assertRequest(
            0,
            'GET',
            $this->baseUrl() . '/root:/folder/file.txt:/content'
        );

        $this->assertSame('Bearer test-token', $request->getHeaderLine('Authorization'));
    }

    public function testReadThrowsForMissingFile(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(404, ['error' => ['code' => 'itemNotFound']]),
        ]);

        $this->expectException(UnableToReadFile::class);

        $adapter->read('missing.txt');
    }

    public function testReadStreamReturnsReadableResource(): void
    {
        $adapter = $this->makeAdapter([
            $this->textResponse(200, 'streamed file contents'),
        ]);

        $resource = $adapter->readStream('folder/file.txt');

        $this->assertIsResource($resource);
        $this->assertSame('streamed file contents', stream_get_contents($resource));

        $this->assertRequest(
            0,
            'GET',
            $this->baseUrl() . '/root:/folder/file.txt:/content'
        );
    }

    public function testFileExistsReturnsTrueWhenMetadataCanBeRead(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, ['id' => 'item-1', 'name' => 'exists.txt', 'file' => []]),
        ]);

        $this->assertTrue($adapter->fileExists('exists.txt'));
        $this->assertRequest(0, 'GET', $this->baseUrl() . '/root:/exists.txt');
    }

    public function testFileExistsReturnsFalseOnNotFound(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(404, ['error' => ['code' => 'itemNotFound']]),
        ]);

        $this->assertFalse($adapter->fileExists('missing.txt'));
    }

    public function testDirectoryExistsReturnsTrueForFolder(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, ['id' => 'folder-1', 'folder' => ['childCount' => 0]]),
        ]);

        $this->assertTrue($adapter->directoryExists('folder'));
    }

    public function testDirectoryExistsReturnsFalseForFile(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, ['id' => 'item-1', 'file' => []]),
        ]);

        $this->assertFalse($adapter->directoryExists('file.txt'));
    }

    public function testDeleteSendsDeleteRequest(): void
    {
        $adapter = $this->makeAdapter([
            $this->emptyResponse(204),
        ]);

        $adapter->delete('folder/file.txt');

        $this->assertRequest(0, 'DELETE', $this->baseUrl() . '/root:/folder/file.txt');
    }

    public function testDeleteThrowsOnApiError(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(500, ['error' => ['message' => 'boom']]),
        ]);

        $this->expectException(\League\Flysystem\UnableToDeleteFile::class);

        $adapter->delete('folder/file.txt');
    }

    public function testDeleteDirectorySendsDeleteRequest(): void
    {
        $adapter = $this->makeAdapter([
            $this->emptyResponse(204),
        ]);

        $adapter->deleteDirectory('folder');

        $this->assertRequest(0, 'DELETE', $this->baseUrl() . '/root:/folder');
    }

    public function testCreateDirectoryInParentFolder(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(201, ['id' => 'folder-2', 'name' => 'child']),
        ]);

        $adapter->createDirectory('parent/child', new Config());

        $request = $this->assertRequest(
            0,
            'POST',
            $this->baseUrl() . '/root:/parent:/children'
        );

        $json = $this->requestJson($request);
        $this->assertSame('child', $json['name']);
        $this->assertSame('fail', $json['@microsoft.graph.conflictBehavior']);
        $this->assertArrayHasKey('folder', $json);
    }

    public function testCreateDirectoryAtRoot(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(201, ['id' => 'folder-2', 'name' => 'top']),
        ]);

        $adapter->createDirectory('top', new Config());

        $request = $this->assertRequest(0, 'POST', $this->baseUrl() . '/root/children');
        $this->assertSame('top', $this->requestJson($request)['name']);
    }

    public function testListContentsListsFilesAndFolders(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, [
                'value' => [
                    [
                        'name' => 'Sub Folder',
                        'folder' => ['childCount' => 1],
                        'lastModifiedDateTime' => '2024-01-02T03:04:05Z',
                    ],
                    [
                        'name' => 'report.pdf',
                        'size' => 2048,
                        'file' => ['mimeType' => 'application/pdf'],
                        'lastModifiedDateTime' => '2024-02-03T04:05:06Z',
                    ],
                ],
            ]),
        ]);

        $items = iterator_to_array($adapter->listContents('docs', false));

        $this->assertCount(2, $items);
        $this->assertInstanceOf(DirectoryAttributes::class, $items[0]);
        $this->assertSame('docs/Sub Folder', $items[0]->path());
        $this->assertSame(strtotime('2024-01-02T03:04:05Z'), $items[0]->lastModified());

        $this->assertInstanceOf(FileAttributes::class, $items[1]);
        $this->assertSame('docs/report.pdf', $items[1]->path());
        $this->assertSame(2048, $items[1]->fileSize());
        $this->assertSame('application/pdf', $items[1]->mimeType());
        $this->assertSame(strtotime('2024-02-03T04:05:06Z'), $items[1]->lastModified());

        $this->assertRequest(0, 'GET', $this->baseUrl() . '/root:/docs:/children');
    }

    public function testListContentsDeepRecursesIntoFolders(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, [
                'value' => [
                    [
                        'name' => 'nested',
                        'folder' => ['childCount' => 1],
                    ],
                ],
            ]),
            $this->jsonResponse(200, [
                'value' => [
                    [
                        'name' => 'file.txt',
                        'size' => 12,
                        'file' => ['mimeType' => 'text/plain'],
                    ],
                ],
            ]),
        ]);

        $items = iterator_to_array($adapter->listContents('', true), false);

        $this->assertCount(2, $items);
        $this->assertTrue($items[0]->isDir());
        $this->assertSame('nested', $items[0]->path());
        $this->assertTrue($items[1]->isFile());
        $this->assertSame('nested/file.txt', $items[1]->path());

        $this->assertRequest(0, 'GET', $this->baseUrl() . '/root/children');
        $this->assertRequest(1, 'GET', $this->baseUrl() . '/root:/nested:/children');
    }

    public function testLastModifiedReturnsTimestamp(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, [
                'id' => 'item-1',
                'lastModifiedDateTime' => '2024-01-02T03:04:05Z',
            ]),
        ]);

        $attributes = $adapter->lastModified('file.txt');

        $this->assertSame(strtotime('2024-01-02T03:04:05Z'), $attributes->lastModified());
    }

    public function testFileSizeReturnsSize(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, ['id' => 'item-1', 'size' => 4096]),
        ]);

        $attributes = $adapter->fileSize('file.txt');

        $this->assertSame(4096, $attributes->fileSize());
    }

    public function testMimeTypeReturnsMimeType(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, [
                'id' => 'item-1',
                'size' => 100,
                'lastModifiedDateTime' => '2024-01-02T03:04:05Z',
                'file' => ['mimeType' => 'text/plain'],
            ]),
        ]);

        $attributes = $adapter->mimeType('file.txt');

        $this->assertSame('text/plain', $attributes->mimeType());
        $this->assertSame(100, $attributes->fileSize());
        $this->assertSame(strtotime('2024-01-02T03:04:05Z'), $attributes->lastModified());
    }

    public function testGetMetadataReturnsApiPayload(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, ['id' => 'item-1', 'name' => 'file.txt']),
        ]);

        $metadata = $adapter->getMetadata('file.txt');

        $this->assertSame('item-1', $metadata['id']);
        $this->assertSame('file.txt', $metadata['name']);
    }

    public function testGetMetadataThrowsOnError(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(404, ['error' => ['code' => 'itemNotFound']]),
        ]);

        $this->expectException(UnableToRetrieveMetadata::class);

        $adapter->getMetadata('missing.txt');
    }

    public function testGetUrlCreatesSharingLink(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, ['id' => 'item-1']),
            $this->jsonResponse(200, [
                'link' => ['webUrl' => 'https://onedrive.live.com/share/abc'],
            ]),
        ]);

        $url = $adapter->getUrl('folder/file.txt');

        $this->assertSame('https://onedrive.live.com/share/abc', $url);

        $this->assertRequest(0, 'GET', $this->baseUrl() . '/root:/folder/file.txt');

        $request = $this->assertRequest(
            1,
            'POST',
            $this->baseUrl() . '/items/item-1/createLink'
        );

        $this->assertSame('view', $this->requestJson($request)['type']);
        $this->assertSame('anonymous', $this->requestJson($request)['scope']);
    }

    public function testGetUrlFallsBackWhenMetadataHasNoId(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, ['name' => 'file.txt']),
        ]);

        $url = $adapter->getUrl('folder/file.txt');

        $this->assertStringContainsString('onedrive.live.com', $url);
        $this->assertStringContainsString('user-123', $url);
    }

    public function testGetUrlThroughLaravelFilesystemAdapter(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, ['id' => 'item-1']),
            $this->jsonResponse(200, [
                'link' => ['webUrl' => 'https://onedrive.live.com/share/abc'],
            ]),
        ]);

        $filesystem = new \League\Flysystem\Filesystem($adapter);
        $laravelAdapter = new \Illuminate\Filesystem\FilesystemAdapter($filesystem, $adapter, []);

        $this->assertSame('https://onedrive.live.com/share/abc', $laravelAdapter->url('folder/file.txt'));

        $this->assertRequest(0, 'GET', $this->baseUrl() . '/root:/folder/file.txt');
        $this->assertRequest(1, 'POST', $this->baseUrl() . '/items/item-1/createLink');
    }

    public function testSetVisibilityIsNotSupported(): void
    {
        $adapter = $this->makeAdapter([]);

        $this->expectException(UnableToSetVisibility::class);

        $adapter->setVisibility('file.txt', 'public');
    }

    public function testVisibilityIsNotSupported(): void
    {
        $adapter = $this->makeAdapter([]);

        $this->expectException(UnableToRetrieveMetadata::class);

        $adapter->visibility('file.txt');
    }

    public function testBasePathIsPrependedToApiRequests(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, ['id' => 'item-1']),
        ], 'MyApp');

        $adapter->getMetadata('folder/file.txt');

        $this->assertRequest(
            0,
            'GET',
            $this->baseUrl() . '/root:/MyApp/folder/file.txt'
        );
    }

    public function testMoveUsesSinglePatchWithoutCopyOrDelete(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, ['id' => 'item-1', 'name' => 'renamed.txt']),
        ]);

        $adapter->move('folder/source.txt', 'archive/renamed.txt', new Config());

        $this->assertCount(1, $this->history);

        $request = $this->assertRequest(
            0,
            'PATCH',
            $this->baseUrl() . '/root:/folder/source.txt?@microsoft.graph.conflictBehavior=replace'
        );

        $json = $this->requestJson($request);
        $this->assertSame('/drive/root:/archive', $json['parentReference']['path']);
        $this->assertSame('renamed.txt', $json['name']);
    }

    public function testMoveToRootUsesRootParentReference(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, ['id' => 'item-1']),
        ]);

        $adapter->move('folder/source.txt', 'moved.txt', new Config());

        $this->assertRequest(
            0,
            'PATCH',
            $this->baseUrl() . '/root:/folder/source.txt?@microsoft.graph.conflictBehavior=replace'
        );

        $this->assertSame('/drive/root:', $this->requestJson($this->lastRequest())['parentReference']['path']);
    }

    public function testMoveThrowsOnApiError(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(409, ['error' => ['code' => 'nameAlreadyExists']]),
        ]);

        $this->expectException(\League\Flysystem\UnableToMoveFile::class);

        $adapter->move('source.txt', 'destination.txt', new Config());
    }

    public function testCopyUsesRootParentReferenceAndPollsMonitorUntilCompleted(): void
    {
        $adapter = $this->makeAdapter([
            $this->emptyResponse(202, ['Location' => 'https://monitor.example/operations/1']),
            $this->jsonResponse(202, ['status' => 'inProgress']),
            $this->jsonResponse(202, ['status' => 'completed']),
        ]);

        $adapter->copy('folder/source.txt', 'archive/target.txt', new Config());

        $this->assertCount(3, $this->history);

        $copyRequest = $this->assertRequest(
            0,
            'POST',
            $this->baseUrl() . '/root:/folder/source.txt:/copy'
        );

        $json = $this->requestJson($copyRequest);
        $this->assertSame('/drive/root:/archive', $json['parentReference']['path']);
        $this->assertSame('target.txt', $json['name']);
        $this->assertSame('Bearer test-token', $copyRequest->getHeaderLine('Authorization'));

        $progressRequest = $this->assertRequest(1, 'GET', 'https://monitor.example/operations/1');
        $this->assertFalse($progressRequest->hasHeader('Authorization'));
        $this->assertRequest(2, 'GET', 'https://monitor.example/operations/1');
    }

    public function testCopyToRootUsesRootParentReference(): void
    {
        $adapter = $this->makeAdapter([
            $this->emptyResponse(202, ['Location' => 'https://monitor.example/operations/2']),
            $this->jsonResponse(200, ['status' => 'completed']),
        ]);

        $adapter->copy('folder/source.txt', 'target.txt', new Config());

        $copyRequest = $this->assertRequest(
            0,
            'POST',
            $this->baseUrl() . '/root:/folder/source.txt:/copy'
        );

        $this->assertSame('/drive/root:', $this->requestJson($copyRequest)['parentReference']['path']);
    }

    public function testCopyTreatsRedirectFromMonitorAsCompleted(): void
    {
        $adapter = $this->makeAdapter([
            $this->emptyResponse(202, ['Location' => 'https://monitor.example/operations/redirect']),
            $this->emptyResponse(303, ['Location' => 'https://graph.microsoft.com/v1.0/me/drive/items/item-1']),
        ]);

        $adapter->copy('source.txt', 'target.txt', new Config());

        $this->assertCount(2, $this->history);
        $this->assertRequest(1, 'GET', 'https://monitor.example/operations/redirect');
    }

    public function testCopyThrowsWhenMonitorReportsFailure(): void
    {
        $adapter = $this->makeAdapter([
            $this->emptyResponse(202, ['Location' => 'https://monitor.example/operations/3']),
            $this->jsonResponse(202, [
                'status' => 'failed',
                'error' => ['code' => 'nameAlreadyExists', 'message' => 'Name already exists'],
            ]),
        ]);

        try {
            $adapter->copy('source.txt', 'target.txt', new Config());
            $this->fail('Expected UnableToCopyFile was not thrown.');
        } catch (UnableToCopyFile $exception) {
            $this->assertStringContainsString('Name already exists', $exception->getPrevious()->getMessage());
        }
    }

    public function testCopyThrowsWhenMonitorTimesOut(): void
    {
        $adapter = $this->makeAdapter([
            $this->emptyResponse(202, ['Location' => 'https://monitor.example/operations/4']),
            $this->jsonResponse(202, ['status' => 'inProgress']),
        ], null, 0);

        try {
            $adapter->copy('source.txt', 'target.txt', new Config());
            $this->fail('Expected UnableToCopyFile was not thrown.');
        } catch (UnableToCopyFile $exception) {
            $this->assertStringContainsString('timed out', $exception->getPrevious()->getMessage());
        }
    }

    public function testCopyThrowsOnApiError(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(409, ['error' => ['code' => 'nameAlreadyExists']]),
        ]);

        $this->expectException(UnableToCopyFile::class);

        $adapter->copy('source.txt', 'destination.txt', new Config());
    }

    public function testDeleteTreatsNotFoundAsSuccess(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(404, ['error' => ['code' => 'itemNotFound']]),
        ]);

        $adapter->delete('missing.txt');

        $this->assertRequest(0, 'DELETE', $this->baseUrl() . '/root:/missing.txt');
    }

    public function testDeleteDirectoryTreatsNotFoundAsSuccess(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(404, ['error' => ['code' => 'itemNotFound']]),
        ]);

        $adapter->deleteDirectory('missing-folder');

        $this->assertRequest(0, 'DELETE', $this->baseUrl() . '/root:/missing-folder');
    }

    public function testListContentsFollowsOdataNextLink(): void
    {
        $nextLink = $this->baseUrl() . '/root:/docs:/children?$skiptoken=page2';

        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, [
                'value' => [
                    ['name' => 'first.txt', 'size' => 1, 'file' => ['mimeType' => 'text/plain']],
                ],
                '@odata.nextLink' => $nextLink,
            ]),
            $this->jsonResponse(200, [
                'value' => [
                    ['name' => 'second.txt', 'size' => 2, 'file' => ['mimeType' => 'text/plain']],
                ],
            ]),
        ]);

        $items = iterator_to_array($adapter->listContents('docs', false), false);

        $this->assertCount(2, $items);
        $this->assertSame('docs/first.txt', $items[0]->path());
        $this->assertSame('docs/second.txt', $items[1]->path());

        $this->assertRequest(0, 'GET', $this->baseUrl() . '/root:/docs:/children');
        $this->assertRequest(1, 'GET', $nextLink);
        $this->assertSame('Bearer test-token', $this->requestAt(1)->getHeaderLine('Authorization'));
    }

    public function testListContentsReturnsEmptyOnNotFound(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(404, ['error' => ['code' => 'itemNotFound']]),
        ]);

        $this->assertSame([], iterator_to_array($adapter->listContents('missing', false)));
    }

    public function testListContentsThrowsOnNonNotFoundApiError(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(500, ['error' => ['message' => 'boom']]),
        ]);

        $this->expectException(UnableToListContents::class);

        iterator_to_array($adapter->listContents('docs', false));
    }

    public function testPathSegmentsAreUrlEncoded(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, ['id' => 'item-1']),
        ]);

        $adapter->getMetadata('folder name/a#b%c?d.txt');

        $this->assertRequest(
            0,
            'GET',
            $this->baseUrl() . '/root:/folder%20name/a%23b%25c%3Fd.txt'
        );
    }

    public function testDirectoryPathSegmentsAreUrlEncodedForListing(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, ['value' => []]),
        ]);

        iterator_to_array($adapter->listContents('folder name/dir#1%?', false));

        $this->assertRequest(
            0,
            'GET',
            $this->baseUrl() . '/root:/folder%20name/dir%231%25%3F:/children'
        );
    }

    public function testBasePathWithSpecialCharactersIsUrlEncoded(): void
    {
        $adapter = $this->makeAdapter([
            $this->jsonResponse(200, ['id' => 'item-1']),
        ], 'My App#1');

        $adapter->getMetadata('folder/file.txt');

        $this->assertRequest(
            0,
            'GET',
            $this->baseUrl() . '/root:/My%20App%231/folder/file.txt'
        );
    }
}
