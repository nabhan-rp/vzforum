<?php

/*
 * This file is part of Flarum Serverless (based on Flarum, MIT License).
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace FlarumServerless\Formatter;

use Flarum\Formatter\Formatter;
use Flarum\Foundation\Config;
use FlarumServerless\Bridge\CloudflareBindingsClient;
use Illuminate\Contracts\Cache\Repository;
use s9e\TextFormatter\Parser;
use s9e\TextFormatter\Renderer;

/**
 * Stateless/multi-container safe subclass of Flarum's TextFormatter service.
 *
 * Why this is needed on Cloudflare Containers + KV:
 *  1. `Flarum\Formatter\Formatter` stores the serialized `['parser', 'renderer', 'js']` bundle in
 *     durable KV (`flarum.formatter`), while `s9e\TextFormatter`'s PHP engine writes the generated
 *     `Renderer_<sha1>.php` class file to ephemeral `/tmp/flarum-storage/formatter/`.
 *  2. Core `Formatter` only registers its `Renderer_*` autoloader inside `getRenderer()`, NOT inside
 *     `getParser()` or `getJs()`. Calling `parse()` before `render()` unserializes the cached bundle
 *     without the autoloader, turning `$renderer` into `__PHP_Incomplete_Class`.
 *  3. Across container restarts/scale-out, `/tmp/flarum-storage/formatter/` starts empty while KV
 *     retains `flarum.formatter`.
 *
 * `ServerlessFormatter` registers the autoloader eagerly at construction time, mirrors compiled
 * `Renderer_<sha1>.php` source into Cloudflare KV, lazily hydrates `/tmp` on cold starts, and
 * self-heals if an incomplete/stale cache entry is ever encountered.
 */
class ServerlessFormatter extends Formatter
{
    private const KV_RENDERER_PREFIX = 'flarum:formatter:';

    /** @var array<string, CloudflareBindingsClient> */
    private static array $autoloadDirs = [];

    private static bool $autoloaderInstalled = false;

    private readonly CloudflareBindingsClient $client;

    public function __construct(
        Repository $cache,
        string $cacheDir,
        ?Config $config = null,
        ?CloudflareBindingsClient $client = null
    ) {
        parent::__construct($cache, $cacheDir, $config);
        $this->client = $client ?? new CloudflareBindingsClient();
        $this->ensureRendererAutoloader();
    }

    protected function getComponent(string $name): mixed
    {
        $this->ensureRendererAutoloader();

        $formatter = $this->cache->get('flarum.formatter');

        if (! $this->isValidFormatterBundle($formatter)) {
            if ($formatter !== null) {
                $this->cache->forget('flarum.formatter');
                $this->renderer = null;
            }

            if (! is_dir($this->cacheDir)) {
                @mkdir($this->cacheDir, 0775, true);
            }

            $formatter = $this->getConfigurator()->finalize();
            $this->persistRendererClassToKv($formatter['renderer'] ?? null);
            $this->cache->forever('flarum.formatter', $formatter);
        }

        return $formatter[$name];
    }

    public function flush(): void
    {
        parent::flush();

        if (! $this->client->isLocal()) {
            $this->client->kvFlushPrefix(self::KV_RENDERER_PREFIX);
        }

        foreach (glob($this->cacheDir.'/Renderer_*.php') ?: [] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    private function ensureRendererAutoloader(): void
    {
        if (! is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0775, true);
        }

        self::$autoloadDirs[$this->cacheDir] = $this->client;
        $this->rendererAutoloaded = true;

        if (self::$autoloaderInstalled) {
            return;
        }

        spl_autoload_register(static function (string $class): void {
            if (preg_match('/^Renderer_[A-Za-z0-9_]+$/', $class) !== 1) {
                return;
            }

            foreach (self::$autoloadDirs as $dir => $client) {
                $file = $dir.'/'.$class.'.php';

                if (! is_file($file) && ! $client->isLocal()) {
                    $phpCode = $client->kvGet(self::KV_RENDERER_PREFIX.$class);
                    if (is_string($phpCode) && $phpCode !== '') {
                        self::writeFileAtomically($file, $phpCode);
                    }
                }

                if (is_file($file)) {
                    include_once $file;

                    return;
                }
            }
        });

        self::$autoloaderInstalled = true;
    }

    private function isValidFormatterBundle(mixed $formatter): bool
    {
        return is_array($formatter)
            && isset($formatter['parser'], $formatter['renderer'], $formatter['js'])
            && $formatter['parser'] instanceof Parser
            && $formatter['renderer'] instanceof Renderer
            && is_string($formatter['js']);
    }

    private function persistRendererClassToKv(mixed $renderer): void
    {
        if (! ($renderer instanceof Renderer) || $this->client->isLocal()) {
            return;
        }

        $rendererClass = get_class($renderer);
        if (preg_match('/^Renderer_[A-Za-z0-9_]+$/', $rendererClass) !== 1) {
            return;
        }

        $file = $this->cacheDir.'/'.$rendererClass.'.php';
        if (! is_file($file)) {
            return;
        }

        $phpCode = @file_get_contents($file);
        if (is_string($phpCode) && $phpCode !== '') {
            $this->client->kvPut(self::KV_RENDERER_PREFIX.$rendererClass, $phpCode, null);
        }
    }

    private static function writeFileAtomically(string $file, string $contents): void
    {
        $dir = dirname($file);
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $tmp = $file.'.tmp.'.bin2hex(random_bytes(6));
        if (@file_put_contents($tmp, $contents) !== false) {
            if (! @rename($tmp, $file)) {
                @unlink($tmp);
            }
        }
    }
}
