<?php

declare(strict_types=1);

namespace KalprajSolutions\LaravelOnedriveFilesystem;

use GuzzleHttp\Psr7\Utils;
use League\Flysystem\AdapterInterface;
use League\Flysystem\Config;
use Throwable;

/**
 * Flysystem 1 adapter used by Laravel 8.
 */
class OneDriveV1Adapter implements AdapterInterface
{
    private GraphClient $graph;

    public function __construct(GraphClient $graph)
    {
        $this->graph = $graph;
    }

    public function has($path)
    {
        try {
            $this->graph->getMetadata($path);

            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    public function read($path)
    {
        try {
            $contents = $this->graph->getContent($path);

            return [
                'type' => 'file',
                'path' => $path,
                'contents' => $contents,
            ];
        } catch (Throwable $e) {
            return false;
        }
    }

    public function readStream($path)
    {
        try {
            return [
                'type' => 'file',
                'path' => $path,
                'stream' => $this->graph->getStream($path),
            ];
        } catch (Throwable $e) {
            return false;
        }
    }

    public function listContents($directory = '', $recursive = false)
    {
        try {
            $contents = [];

            $this->collectContents((string) $directory, (bool) $recursive, $contents);

            return $contents;
        } catch (GraphException $e) {
            if ($e->getStatusCode() === 404) {
                return [];
            }

            throw $e;
        }
    }

    public function getMetadata($path)
    {
        try {
            return $this->normalizeMetadata($path, $this->graph->getMetadata($path));
        } catch (Throwable $e) {
            return false;
        }
    }

    public function getSize($path)
    {
        $metadata = $this->getMetadata($path);

        return is_array($metadata) && array_key_exists('size', $metadata) ? $metadata : false;
    }

    public function getMimetype($path)
    {
        $metadata = $this->getMetadata($path);

        return is_array($metadata) && array_key_exists('mimetype', $metadata) ? $metadata : false;
    }

    public function getTimestamp($path)
    {
        $metadata = $this->getMetadata($path);

        return is_array($metadata) && array_key_exists('timestamp', $metadata) ? $metadata : false;
    }

    public function getVisibility($path)
    {
        return false;
    }

    public function write($path, $contents, Config $config)
    {
        try {
            $stream = Utils::streamFor($contents);
            $this->graph->upload($path, $stream, strlen($contents));

            return ['type' => 'file', 'path' => $path, 'size' => strlen($contents)];
        } catch (Throwable $e) {
            return false;
        }
    }

    public function writeStream($path, $resource, Config $config)
    {
        try {
            $stream = Utils::streamFor($resource);
            $size = $stream->getSize();

            if ($size === null && is_resource($resource)) {
                $stat = fstat($resource);
                $size = $stat['size'] ?? null;
            }

            if ($size === null) {
                return false;
            }

            $this->graph->upload($path, $stream, (int) $size);

            return ['type' => 'file', 'path' => $path, 'size' => (int) $size];
        } catch (Throwable $e) {
            return false;
        }
    }

    public function update($path, $contents, Config $config)
    {
        return $this->write($path, $contents, $config);
    }

    public function updateStream($path, $resource, Config $config)
    {
        return $this->writeStream($path, $resource, $config);
    }

    public function rename($path, $newpath)
    {
        try {
            $this->graph->move($path, $newpath);

            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    public function copy($path, $newpath)
    {
        try {
            $this->graph->copy($path, $newpath);

            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    public function delete($path)
    {
        try {
            $this->graph->delete($path);

            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    public function deleteDir($dirname)
    {
        try {
            $this->graph->delete($dirname);

            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    public function createDir($dirname, Config $config)
    {
        try {
            $this->graph->createDirectory($dirname);

            return ['type' => 'dir', 'path' => $dirname];
        } catch (Throwable $e) {
            return false;
        }
    }

    public function setVisibility($path, $visibility)
    {
        return false;
    }

    public function getUrl(string $path): string
    {
        return $this->graph->getUrl($path);
    }

    /**
     * Collect listing entries into the output array.
     */
    private function collectContents(string $directory, bool $recursive, array &$contents): void
    {
        $basePath = trim($directory, '/');
        $items = $this->graph->listChildren($directory);

        foreach ($items as $item) {
            $name = $item['name'] ?? '';
            $itemPath = $basePath === '' ? $name : $basePath . '/' . $name;
            $metadata = $this->normalizeMetadata($itemPath, $item);

            $contents[] = $metadata;

            if ($recursive && isset($item['folder'])) {
                $this->collectContents($itemPath, true, $contents);
            }
        }
    }

    /**
     * Convert a Graph driveItem into Flysystem 1 metadata.
     */
    private function normalizeMetadata(string $path, array $item): array
    {
        $metadata = [
            'type' => isset($item['folder']) ? 'dir' : 'file',
            'path' => $path,
        ];

        if (isset($item['size'])) {
            $metadata['size'] = (int) $item['size'];
        }

        if (isset($item['lastModifiedDateTime'])) {
            $metadata['timestamp'] = strtotime($item['lastModifiedDateTime']);
        }

        if (isset($item['file']['mimeType'])) {
            $metadata['mimetype'] = $item['file']['mimeType'];
        }

        return $metadata;
    }
}
