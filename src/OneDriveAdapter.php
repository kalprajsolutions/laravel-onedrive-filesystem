<?php

declare(strict_types=1);

namespace KalprajSolutions\LaravelOnedriveFilesystem;

use GuzzleHttp\Psr7\Utils;
use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;
use Throwable;

class OneDriveAdapter implements FilesystemAdapter
{
    private GraphClient $graph;

    /**
     * Create a new OneDrive adapter instance.
     */
    public function __construct(
        string $accessToken = '',
        string $userId = '',
        ?string $basePath = null,
        ?GraphClient $graph = null
    ) {
        $this->graph = $graph ?? new GraphClient(
            $userId,
            static function () use ($accessToken): string {
                return $accessToken;
            },
            $basePath
        );
    }

    /**
     * Check if a file exists.
     */
    public function fileExists(string $path): bool
    {
        try {
            $this->graph->getMetadata($path);

            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Check if a directory exists.
     */
    public function directoryExists(string $path): bool
    {
        try {
            $metadata = $this->graph->getMetadata($path);

            return isset($metadata['folder']);
        } catch (Throwable $e) {
            return false;
        }
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $stream = Utils::streamFor($contents);

        try {
            $this->graph->upload($path, $stream, strlen($contents));
        } catch (Throwable $e) {
            throw UnableToWriteFile::atLocation($path, $e->getMessage(), $e);
        }
    }

    /**
     * Write a stream to a file.
     */
    public function writeStream(string $path, $contents, Config $config): void
    {
        if (! is_resource($contents) && ! $contents instanceof \Psr\Http\Message\StreamInterface) {
            throw UnableToWriteFile::atLocation($path, 'Invalid stream supplied.');
        }

        $stream = $contents instanceof \Psr\Http\Message\StreamInterface
            ? $contents
            : Utils::streamFor($contents);

        $size = $stream->getSize();

        if ($size === null) {
            throw UnableToWriteFile::atLocation(
                $path,
                'Unable to determine stream size.'
            );
        }

        try {
            $this->graph->upload($path, $stream, $size);
        } catch (Throwable $e) {
            throw UnableToWriteFile::atLocation($path, $e->getMessage(), $e);
        }
    }

    /**
     * Read a file.
     */
    public function read(string $path): string
    {
        try {
            return $this->graph->getContent($path);
        } catch (Throwable $e) {
            throw UnableToReadFile::fromLocation($path, $e->getMessage(), $e);
        }
    }

    /**
     * Read a file as a stream.
     */
    public function readStream(string $path)
    {
        try {
            return $this->graph->getStream($path);
        } catch (Throwable $e) {
            throw UnableToReadFile::fromLocation($path, $e->getMessage(), $e);
        }
    }

    /**
     * Delete a file.
     */
    public function delete(string $path): void
    {
        try {
            $this->graph->delete($path);
        } catch (Throwable $e) {
            throw UnableToDeleteFile::atLocation($path, $e->getMessage(), $e);
        }
    }

    /**
     * Delete a directory.
     */
    public function deleteDirectory(string $path): void
    {
        try {
            $this->graph->delete($path);
        } catch (Throwable $e) {
            throw UnableToDeleteDirectory::atLocation($path, $e->getMessage(), $e);
        }
    }

    /**
     * Create a directory.
     */
    public function createDirectory(string $path, Config $config): void
    {
        try {
            $this->graph->createDirectory($path);
        } catch (Throwable $e) {
            throw UnableToCreateDirectory::atLocation($path, $e->getMessage(), $e);
        }
    }

    /**
     * List directory contents.
     */
    public function listContents(string $path, bool $deep = false): iterable
    {
        try {
            $values = $this->graph->listChildren($path);
            $basePath = trim($path, '/');

            foreach ($values as $item) {
                $name = $item['name'] ?? '';
                $itemPath = $basePath === '' ? $name : $basePath . '/' . $name;
                $lastModified = isset($item['lastModifiedDateTime'])
                    ? strtotime($item['lastModifiedDateTime'])
                    : null;

                if (isset($item['folder'])) {
                    yield new DirectoryAttributes(
                        $itemPath,
                        null,
                        $lastModified
                    );

                    if ($deep) {
                        yield from $this->listContents($itemPath, true);
                    }
                } else {
                    yield new FileAttributes(
                        $itemPath,
                        $item['size'] ?? null,
                        null,
                        $lastModified,
                        $item['file']['mimeType'] ?? null
                    );
                }
            }
        } catch (GraphException $e) {
            if ($e->getStatusCode() === 404) {
                return;
            }

            throw UnableToListContents::atLocation($path, $deep, $e);
        } catch (Throwable $e) {
            throw UnableToListContents::atLocation($path, $deep, $e);
        }
    }

    /**
     * Move a file.
     */
    public function move(string $source, string $destination, Config $config): void
    {
        try {
            $this->graph->move($source, $destination);
        } catch (Throwable $e) {
            throw UnableToMoveFile::fromLocationTo($source, $destination, $e);
        }
    }

    /**
     * Copy a file.
     */
    public function copy(string $source, string $destination, Config $config): void
    {
        try {
            $this->graph->copy($source, $destination);
        } catch (Throwable $e) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $e);
        }
    }

    /**
     * Get last modified timestamp.
     */
    public function lastModified(string $path): FileAttributes
    {
        $metadata = $this->getMetadata($path);
        $timestamp = isset($metadata['lastModifiedDateTime'])
            ? strtotime($metadata['lastModifiedDateTime'])
            : null;

        return new FileAttributes($path, null, null, $timestamp);
    }

    /**
     * Get file size.
     */
    public function fileSize(string $path): FileAttributes
    {
        $metadata = $this->getMetadata($path);

        return new FileAttributes($path, $metadata['size'] ?? null);
    }

    /**
     * Get MIME type.
     */
    public function mimeType(string $path): FileAttributes
    {
        $metadata = $this->getMetadata($path);
        $timestamp = isset($metadata['lastModifiedDateTime'])
            ? strtotime($metadata['lastModifiedDateTime'])
            : null;

        return new FileAttributes(
            $path,
            $metadata['size'] ?? null,
            null,
            $timestamp,
            $metadata['file']['mimeType'] ?? null
        );
    }

    /**
     * Get metadata for an item.
     */
    public function getMetadata(string $path): array
    {
        try {
            return $this->graph->getMetadata($path);
        } catch (Throwable $e) {
            throw UnableToRetrieveMetadata::create($path, 'metadata', $e->getMessage(), $e);
        }
    }

    /**
     * Create an upload session for large files.
     */
    public function createUploadSession(string $path): string
    {
        return $this->graph->createUploadSession($path);
    }

    /**
     * Get a sharing URL for a file.
     */
    public function getUrl(string $path): string
    {
        try {
            return $this->graph->getUrl($path);
        } catch (Throwable $e) {
            throw UnableToRetrieveMetadata::create($path, 'url', $e->getMessage(), $e);
        }
    }

    /**
     * Set visibility (not supported by OneDrive).
     */
    public function setVisibility(string $path, string $visibility): void
    {
        throw UnableToSetVisibility::atLocation($path, 'OneDrive does not support visibility settings.');
    }

    /**
     * Get visibility (not supported by OneDrive).
     */
    public function visibility(string $path): FileAttributes
    {
        throw UnableToRetrieveMetadata::visibility($path, 'OneDrive does not support visibility settings.');
    }
}
