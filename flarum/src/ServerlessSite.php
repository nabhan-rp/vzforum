<?php

/*
 * This file is part of Flarum Serverless (based on Flarum, MIT License).
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace FlarumServerless;

use Flarum\Foundation\Application;
use Flarum\Foundation\Config;
use Flarum\Foundation\InstalledSite;
use Flarum\Foundation\Paths;
use Flarum\Foundation\Site;
use Flarum\Foundation\SiteInterface;
use FlarumServerless\Bridge\CloudflareBindingsClient;
use FlarumServerless\Cache\KvCacheStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Arr;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;

/**
 * Zero-configuration serverless bootstrap for Flarum v2.0.
 *
 * Eliminates the need for a writable `config.php` file on disk by dynamically
 * constructing Flarum's `Config` from Cloudflare environment variables and
 * incoming request headers.
 */
class ServerlessSite extends Site
{
    public static function fromEnvironment(string $basePath): SiteInterface
    {
        // If a traditional config.php exists locally and we're in local mode, respect it.
        $client = new CloudflareBindingsClient();
        $storagePath = self::resolveWritableStoragePath($basePath, $client);

        $paths = new Paths([
            'base' => $basePath,
            'public' => $basePath.'/public',
            'storage' => $storagePath,
        ]);

        if (! defined('FLARUM_START')) {
            define('FLARUM_START', microtime(true));
        }

        date_default_timezone_set('UTC');

        $configArray = self::buildConfigArray($basePath, $client);
        $config = new Config($configArray);

        ini_set('display_errors', $config->inDebugMode() ? '1' : '0');
        if (function_exists('error_reporting') && ! $config->inDebugMode()) {
            error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
        }

        $site = new class($paths, $config, $client) extends InstalledSite {
            public function __construct(
                Paths $paths,
                Config $config,
                private readonly CloudflareBindingsClient $client
            ) {
                parent::__construct($paths, $config);
            }

            protected function registerLogger(Container $container): void
            {
                parent::registerLogger($container);

                if (! $this->client->isLocal()) {
                    $logLevel = $this->config->inDebugMode() ? Level::Debug : Level::Info;
                    $stderrHandler = new StreamHandler('php://stderr', $logLevel);
                    $stderrHandler->setFormatter(new JsonFormatter());

                    $logger = $container->make('log');
                    if ($logger instanceof Logger) {
                        $logger->pushHandler($stderrHandler);
                    }
                }
            }

            protected function registerCache(Container $container): void
            {
                parent::registerCache($container);

                if (! $this->client->isLocal()) {
                    $client = $this->client;
                    $container->singleton('cache.filestore', static function () use ($client): Store {
                        return new KvCacheStore($client);
                    });
                    $container->alias('cache.filestore', Store::class);

                    $container->singleton('cache.store', static function (Container $c): CacheRepository {
                        return new CacheRepository($c->make('cache.filestore'));
                    });
                    $container->alias('cache.store', Repository::class);
                    $container->alias('cache.store', CacheRepository::class);

                    // Register ServerlessServiceProvider as the VERY FIRST booting callback
                    // so D1 (`driver => d1`), R2, KV, and Email drivers are bound BEFORE
                    // ExtensionServiceProvider's booting callback queries `settings` from D1.
                    if ($container instanceof Application) {
                        $container->booting(static function () use ($container): void {
                            $container->register(ServerlessServiceProvider::class);
                        });
                    }
                }
            }
        };

        return $site->extendWith(static::loadExtenders($basePath));
    }

    /**
     * Build Flarum's runtime configuration array without requiring a mutable `config.php`.
     *
     * @return array<string, mixed>
     */
    public static function buildConfigArray(string $basePath, ?CloudflareBindingsClient $client = null): array
    {
        $client ??= new CloudflareBindingsClient();

        // Allow optional static config.php override in local development.
        if ($client->isLocal() && file_exists($basePath.'/config.php')) {
            $local = include $basePath.'/config.php';
            if (is_array($local)) {
                return $local;
            }
        }

        $debug = filter_var(getenv('FLARUM_DEBUG') ?: 'false', FILTER_VALIDATE_BOOLEAN);
        $url = self::detectPublicUrl();
        $dbDriver = getenv('FLARUM_DB_DRIVER') ?: ($client->isLocal() ? 'sqlite' : 'd1');

        $database = match ($dbDriver) {
            'd1' => [
                'driver' => 'd1',
                'database' => getenv('FLARUM_DB_NAME') ?: 'cloudflare-d1',
                'prefix' => getenv('FLARUM_DB_PREFIX') ?: '',
                'prefix_indexes' => true,
                'foreign_key_constraints' => true,
            ],
            'pgsql' => [
                'driver' => 'pgsql',
                'host' => getenv('FLARUM_DB_HOST') ?: '127.0.0.1',
                'port' => (int) (getenv('FLARUM_DB_PORT') ?: 5432),
                'database' => getenv('FLARUM_DB_NAME') ?: 'flarum',
                'username' => getenv('FLARUM_DB_USER') ?: 'postgres',
                'password' => getenv('FLARUM_DB_PASSWORD') ?: '',
                'charset' => 'utf8',
                'prefix' => getenv('FLARUM_DB_PREFIX') ?: '',
                'prefix_indexes' => true,
                'search_path' => getenv('FLARUM_DB_SCHEMA') ?: 'public',
                'sslmode' => getenv('FLARUM_DB_SSLMODE') ?: 'require',
            ],
            'mysql', 'mariadb' => [
                'driver' => $dbDriver,
                'host' => getenv('FLARUM_DB_HOST') ?: '127.0.0.1',
                'port' => (int) (getenv('FLARUM_DB_PORT') ?: 3306),
                'database' => getenv('FLARUM_DB_NAME') ?: 'flarum',
                'username' => getenv('FLARUM_DB_USER') ?: 'root',
                'password' => getenv('FLARUM_DB_PASSWORD') ?: '',
                'charset' => 'utf8mb4',
                'collation' => 'utf8mb4_unicode_ci',
                'prefix' => getenv('FLARUM_DB_PREFIX') ?: '',
                'prefix_indexes' => true,
                'engine' => 'InnoDB',
                'strict' => false,
            ],
            default => [
                'driver' => 'sqlite',
                'database' => getenv('FLARUM_DB_PATH') ?: ($basePath.'/storage/flarum.sqlite'),
                'prefix' => getenv('FLARUM_DB_PREFIX') ?: '',
                'prefix_indexes' => true,
                'foreign_key_constraints' => true,
            ],
        };

        $config = [
            'debug' => $debug,
            'env' => getenv('FLARUM_ENV') ?: 'production',
            'url' => $url,
            'paths' => [
                'api' => 'api',
                'admin' => 'admin',
            ],
            'database' => $database,
            // Flarum v2.0 native database queue — processed automatically by Cloudflare Cron Triggers.
            'queue' => [
                'driver' => getenv('FLARUM_QUEUE_DRIVER') ?: 'database',
            ],
            'headers' => [
                'poweredByHeader' => false,
                'referrerPolicy' => 'same-origin',
            ],
        ];

        // In Cloudflare serverless mode, bind stateless KV sessions & R2 disks automatically.
        if (! $client->isLocal()) {
            $config['session'] = [
                'driver' => 'cloudflare-kv',
                'lifetime' => (int) (getenv('FLARUM_SESSION_LIFETIME') ?: 120),
            ];
            $config['disk_driver'] = [
                'flarum-assets' => 'cloudflare-r2',
                'flarum-avatars' => 'cloudflare-r2',
            ];
        }

        return $config;
    }

    public static function detectPublicUrl(): string
    {
        $configured = getenv('FLARUM_URL');
        if (is_string($configured) && trim($configured) !== '') {
            return rtrim(trim($configured), '/');
        }

        $proto = 'https';
        if (! empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
            $proto = explode(',', (string) $_SERVER['HTTP_X_FORWARDED_PROTO'])[0];
        } elseif (! empty($_SERVER['HTTP_CF_VISITOR'])) {
            $visitor = json_decode((string) $_SERVER['HTTP_CF_VISITOR'], true);
            if (is_array($visitor) && ! empty($visitor['scheme'])) {
                $proto = (string) $visitor['scheme'];
            }
        } elseif (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS'] === 'off') {
            $proto = 'http';
        }

        $host = $_SERVER['HTTP_X_FORWARDED_HOST']
            ?? $_SERVER['HTTP_HOST']
            ?? $_SERVER['SERVER_NAME']
            ?? 'localhost';

        return rtrim(strtolower(trim($proto)).'://'.trim((string) $host), '/');
    }

    /**
     * Prepare an ephemeral writable scratch directory (`/tmp/flarum-storage`) for
     * Blade compiled views, Less temporary cache, and formatter temp files.
     * Durable data (DB, Avatars, Assets, Sessions, Cache) lives in D1, R2, and KV.
     */
    public static function resolveWritableStoragePath(string $basePath, CloudflareBindingsClient $client): string
    {
        $defaultStorage = $basePath.'/storage';
        if ($client->isLocal() && is_writable($defaultStorage)) {
            self::ensureSubdirs($defaultStorage);

            return $defaultStorage;
        }

        $tmpStorage = rtrim(sys_get_temp_dir(), '/').'/flarum-storage';
        self::ensureSubdirs($tmpStorage);

        // Copy precompiled Blade views / formatter cache from read-only image if present.
        foreach (['views', 'formatter', 'locale'] as $precompiled) {
            $srcDir = $defaultStorage.'/'.$precompiled;
            $dstDir = $tmpStorage.'/'.$precompiled;
            if (is_dir($srcDir)) {
                foreach (glob($srcDir.'/*') ?: [] as $file) {
                    if (is_file($file)) {
                        $target = $dstDir.'/'.basename($file);
                        if (! file_exists($target)) {
                            @copy($file, $target);
                        }
                    }
                }
            }
        }

        return $tmpStorage;
    }

    private static function ensureSubdirs(string $root): void
    {
        foreach (['', 'cache', 'formatter', 'less', 'locale', 'logs', 'sessions', 'tmp', 'views'] as $sub) {
            $dir = $sub === '' ? $root : $root.'/'.$sub;
            if (! is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
        }
    }

    /**
     * Re-expose Flarum's static helper for loading `extend.php`.
     *
     * @return array<int, mixed>
     */
    protected static function loadExtenders(string $basePath): array
    {
        $extenderFile = $basePath.'/extend.php';
        if (! file_exists($extenderFile)) {
            return [];
        }

        $extenders = require $extenderFile;

        return is_array($extenders) ? Arr::flatten($extenders) : [];
    }
}
