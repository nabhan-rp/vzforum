<?php

/*
 * This file is part of Flarum Serverless (based on Flarum, MIT License).
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace FlarumServerless\Filesystem;

use FlarumServerless\Bridge\CloudflareBindingsClient;
use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\Visibility;

/**
 * Flysystem v3 adapter backed by Cloudflare R2 through the serverless Worker bindings bridge.
 */
class R2FlysystemAdapter implements FilesystemAdapter
{
    private readonly string $prefix;
    private readonly string $publicBaseUrl;

    public function __construct(
        private readonly CloudflareBindingsClient $client,
        string $prefix = '',
        string $publicBaseUrl = ''
    ) {
        $this->prefix = trim($prefix, '/');
        $this->publicBaseUrl = rtrim($publicBaseUrl, '/');
    }

    public function getUrl(string $path): string
    {
        $relative = ltrim($path, '/');

        return $this->publicBaseUrl !== '' ? $this->publicBaseUrl.'/'.$relative : '/'.$this->key($relative);
    }

    public function fileExists(string $path): bool
    {
        return $this->client->r2Head($this->key($path)) !== null;
    }

    public function directoryExists(string $path): bool
    {
        $prefix = rtrim($this->key($path), '/').'/';

        return count($this->client->r2List($prefix)) > 0;
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $mime = $this->detectMimeType($path, $contents);

        if (! $this->client->r2Put($this->key($path), $contents, $mime)) {
            throw UnableToWriteFile::atLocation($path, 'Cloudflare R2 PUT failed.');
        }
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        $data = stream_get_contents($contents);
        if ($data === false) {
            throw UnableToWriteFile::atLocation($path, 'Could not read input stream.');
        }

        $this->write($path, $data, $config);
    }

    public function read(string $path): string
    {
        $body = $this->client->r2Get($this->key($path));
        if ($body === null) {
            throw UnableToReadFile::fromLocation($path, 'Object not found in Cloudflare R2.');
        }

        return $body;
    }

    public function readStream(string $path)
    {
        $body = $this->read($path);
        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw UnableToReadFile::fromLocation($path, 'Could not open temp stream.');
        }

        fwrite($stream, $body);
        rewind($stream);

        return $stream;
    }

    public function delete(string $path): void
    {
        if (! $this->client->r2Delete($this->key($path))) {
            throw UnableToDeleteFile::atLocation($path, 'Cloudflare R2 DELETE failed.');
        }
    }

    public function deleteDirectory(string $path): void
    {
        $prefix = rtrim($this->key($path), '/');
        $searchPrefix = $prefix === '' ? '' : $prefix.'/';

        try {
            foreach ($this->client->r2List($searchPrefix) as $obj) {
                $this->client->r2Delete($obj['key']);
            }
        } catch (\Throwable $e) {
            throw UnableToDeleteDirectory::atLocation($path, $e->getMessage(), $e);
        }
    }

    public function createDirectory(string $path, Config $config): void
    {
        // Object storage (R2) uses flat key prefixes; directories are implicit.
    }

    public function setVisibility(string $path, string $visibility): void
    {
        // Visibility is governed by Worker route exposure / R2 public bucket settings.
    }

    public function visibility(string $path): FileAttributes
    {
        return new FileAttributes($path, null, Visibility::PUBLIC);
    }

    public function mimeType(string $path): FileAttributes
    {
        $meta = $this->requireHead($path, 'mimeType');

        return new FileAttributes($path, $meta['size'], Visibility::PUBLIC, $meta['uploaded'], $meta['contentType']);
    }

    public function lastModified(string $path): FileAttributes
    {
        $meta = $this->requireHead($path, 'lastModified');

        return new FileAttributes($path, $meta['size'], Visibility::PUBLIC, $meta['uploaded'], $meta['contentType']);
    }

    public function fileSize(string $path): FileAttributes
    {
        $meta = $this->requireHead($path, 'fileSize');

        return new FileAttributes($path, $meta['size'], Visibility::PUBLIC, $meta['uploaded'], $meta['contentType']);
    }

    public function listContents(string $path, bool $deep): iterable
    {
        $basePrefix = trim($this->key($path), '/');
        $listPrefix = $basePrefix === '' ? '' : $basePrefix.'/';
        $rootPrefixWithSlash = $this->prefix === '' ? '' : $this->prefix.'/';
        $seenDirs = [];

        foreach ($this->client->r2List($listPrefix) as $obj) {
            $fullKey = $obj['key'];
            $relativePath = $rootPrefixWithSlash !== '' && str_starts_with($fullKey, $rootPrefixWithSlash)
                ? substr($fullKey, strlen($rootPrefixWithSlash))
                : $fullKey;

            $subPath = trim($path, '/') === ''
                ? $relativePath
                : ltrim(substr($relativePath, strlen(trim($path, '/'))), '/');

            if (! $deep && str_contains($subPath, '/')) {
                $firstDir = explode('/', $subPath, 2)[0];
                $dirPath = trim($path, '/') === '' ? $firstDir : trim($path, '/').'/'.$firstDir;
                if (! isset($seenDirs[$dirPath])) {
                    $seenDirs[$dirPath] = true;
                    yield new DirectoryAttributes($dirPath);
                }
                continue;
            }

            yield new FileAttributes(
                $relativePath,
                $obj['size'],
                Visibility::PUBLIC,
                $obj['uploaded'],
                $obj['contentType']
            );
        }
    }

    public function move(string $source, string $destination, Config $config): void
    {
        try {
            $this->copy($source, $destination, $config);
            $this->delete($source);
        } catch (\Throwable $e) {
            throw UnableToMoveFile::fromLocationTo($source, $destination, $e);
        }
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        try {
            $data = $this->read($source);
            $this->write($destination, $data, $config);
        } catch (\Throwable $e) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $e);
        }
    }

    private function key(string $path): string
    {
        $clean = ltrim($path, '/');

        return $this->prefix === '' ? $clean : $this->prefix.'/'.$clean;
    }

    /**
     * @return array{key: string, size: int, uploaded: int, contentType: string}
     */
    private function requireHead(string $path, string $type): array
    {
        $meta = $this->client->r2Head($this->key($path));
        if ($meta === null) {
            throw UnableToRetrieveMetadata::create($path, $type, 'Object not found in Cloudflare R2.');
        }

        return $meta;
    }

    private function detectMimeType(string $path, string $contents): string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $map = [
            'css' => 'text/css; charset=utf-8',
            'js' => 'application/javascript; charset=utf-8',
            'mjs' => 'application/javascript; charset=utf-8',
            'map' => 'application/json; charset=utf-8',
            'json' => 'application/json; charset=utf-8',
            'wasm' => 'application/wasm',
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'avif' => 'image/avif',
            'ico' => 'image/x-icon',
            'woff' => 'font/woff',
            'woff2' => 'font/woff2',
            'ttf' => 'font/ttf',
            'eot' => 'application/vnd.ms-fontobject',
            'txt' => 'text/plain; charset=utf-8',
        ];

        if (isset($map[$ext])) {
            return $map[$ext];
        }

        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $detected = finfo_buffer($finfo, $contents);
                finfo_close($finfo);
                if (is_string($detected) && $detected !== '') {
                    return $detected;
                }
            }
        }

        return 'application/octet-stream';
    }
}
