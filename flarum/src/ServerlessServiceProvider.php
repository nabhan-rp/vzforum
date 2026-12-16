<?php

/*
 * This file is part of Flarum Serverless (based on Flarum, MIT License).
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace FlarumServerless;

use Flarum\Database\DatabaseMigrationRepository;
use Flarum\Database\MigrationRepositoryInterface;
use Flarum\Formatter\Formatter;
use Flarum\Foundation\AbstractServiceProvider;
use Flarum\Foundation\Config;
use Flarum\Foundation\Paths;
use Flarum\Group\PermissionCache;
use Flarum\Settings\SettingsRepositoryInterface;
use FlarumServerless\Auth\Auth0Config;
use FlarumServerless\Bridge\CloudflareBindingsClient;
use FlarumServerless\Cache\KvCacheStore;
use FlarumServerless\Database\D1Connection;
use FlarumServerless\Database\D1Pdo;
use FlarumServerless\Filesystem\R2FilesystemDriver;
use FlarumServerless\Formatter\ServerlessFormatter;
use FlarumServerless\Mail\CloudflareEmailDriver;
use FlarumServerless\Session\KvSessionDriver;
use FlarumServerless\Setup\ServerlessInstaller;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use PDO;
use Psr\Log\LoggerInterface;

/**
 * Core service provider adapting Flarum v2.0 to stateless Cloudflare serverless environments
 * without modifying any file inside `vendor/flarum/core`.
 */
class ServerlessServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        if ($this->container->bound('flarum.serverless.bootstrapped')) {
            return;
        }
        $this->container->instance('flarum.serverless.bootstrapped', true);

        $this->container->singleton(CloudflareBindingsClient::class, function (): CloudflareBindingsClient {
            return new CloudflareBindingsClient();
        });

        $this->container->singleton(Auth0Config::class, function (Container $container): Auth0Config {
            $cache = $container->bound(Repository::class) ? $container->make(Repository::class) : null;

            return new Auth0Config(
                $container->make(SettingsRepositoryInterface::class),
                $cache instanceof Repository ? $cache : null
            );
        });

        /** @var CloudflareBindingsClient $client */
        $client = $this->container->make(CloudflareBindingsClient::class);

        // 1. Register Cloudflare D1 database, KV cache/session, R2 disks, Formatter, and Email drivers in serverless mode.
        if (! $client->isLocal()) {
            $this->registerD1Database($client);
            $this->registerKvCache($client);
            $this->registerServerlessFormatter($client);
            $this->registerServerlessDrivers();
            $this->registerStderrLogger();
        }
    }

    public function boot(
        SettingsRepositoryInterface $settings,
        ConnectionInterface $db,
        CloudflareBindingsClient $client
    ): void {
        if ($client->isLocal() || $settings->get('serverless.core_permissions_seeded') === '1') {
            return;
        }

        try {
            ServerlessInstaller::seedCoreDefaultPermissions($db);
            $settings->set('serverless.core_permissions_seeded', '1');
            if ($this->container->bound(PermissionCache::class)) {
                $this->container->make(PermissionCache::class)->clear();
            }
        } catch (\Throwable) {
            // Non-fatal during early boot or read-only maintenance states.
        }
    }

    private function registerServerlessDrivers(): void
    {
        if ($this->container->bound('flarum.filesystem.drivers')) {
            $this->container->extend('flarum.filesystem.drivers', static function (array $drivers): array {
                $drivers['cloudflare-r2'] = R2FilesystemDriver::class;

                return $drivers;
            });
        }

        if ($this->container->bound('flarum.session.drivers')) {
            $this->container->extend('flarum.session.drivers', static function (array $drivers): array {
                $drivers['cloudflare-kv'] = KvSessionDriver::class;

                return $drivers;
            });
        }

        if ($this->container->bound('mail.supported_drivers')) {
            $this->container->extend('mail.supported_drivers', static function (array $drivers): array {
                $drivers['cloudflare-email'] = CloudflareEmailDriver::class;

                return $drivers;
            });
        }
    }

    private function registerD1Database(CloudflareBindingsClient $client): void
    {
        Connection::resolverFor('d1', function ($connection, string $database, string $prefix, array $config) use ($client): D1Connection {
            $pdo = $this->createD1Pdo($client);

            return new D1Connection($pdo, $database, $prefix, $config);
        });

        $this->container->singleton(Manager::class, function (Container $container) use ($client): Manager {
            /** @var \Illuminate\Container\Container $container */
            $manager = new Manager($container);
            $config = $container->make('flarum')->config('database');
            $driver = $config['driver'] ?? 'd1';

            if ($driver === 'd1' || $driver === 'sqlite') {
                $pdo = $this->createD1Pdo($client);
                $dbConfig = array_merge($config, [
                    'driver' => 'd1',
                    'database' => $config['database'] ?? 'cloudflare-d1',
                    'prefix' => $config['prefix'] ?? '',
                    'prefix_indexes' => true,
                    'foreign_key_constraints' => true,
                ]);

                $manager->addConnection($dbConfig, 'flarum');

                // Ensure default connection immediately uses our live D1Connection instance.
                $manager->getDatabaseManager()->extend('d1', static function (array $cfg) use ($pdo): D1Connection {
                    return new D1Connection($pdo, (string) ($cfg['database'] ?? 'cloudflare-d1'), (string) ($cfg['prefix'] ?? ''), $cfg);
                });
            } else {
                $config['prefix_indexes'] = true;
                $manager->addConnection($config, 'flarum');
            }

            return $manager;
        });

        $this->container->singleton(ConnectionInterface::class, function (Container $container): ConnectionInterface {
            /** @var ConnectionResolverInterface $resolver */
            $resolver = $container->make(ConnectionResolverInterface::class);

            return $resolver->connection();
        });

        $this->container->singleton(MigrationRepositoryInterface::class, function (Container $container): MigrationRepositoryInterface {
            return new DatabaseMigrationRepository($container->make('flarum.db'), 'migrations');
        });
    }

    private function createD1Pdo(CloudflareBindingsClient $client): PDO
    {
        // In Pure Cloudflare Workers (@workersphp/php-wasm-jspi), prefer native `pdo_cfd1` when loaded.
        if ($client->isWasm() && extension_loaded('pdo_cfd1')) {
            return new PDO('cfd1:DB');
        }

        return new D1Pdo($client);
    }

    private function registerKvCache(CloudflareBindingsClient $client): void
    {
        $this->container->singleton('cache.filestore', function () use ($client): Store {
            return new KvCacheStore($client);
        });
        $this->container->alias('cache.filestore', Store::class);

        $this->container->singleton('cache.store', function (Container $container): CacheRepository {
            return new CacheRepository($container->make('cache.filestore'));
        });
        $this->container->alias('cache.store', Repository::class);
        $this->container->alias('cache.store', CacheRepository::class);
    }

    private function registerServerlessFormatter(CloudflareBindingsClient $client): void
    {
        $this->container->singleton('flarum.formatter', function (Container $container) use ($client): ServerlessFormatter {
            return new ServerlessFormatter(
                new CacheRepository($container->make('cache.filestore')),
                $container->make(Paths::class)->storage.'/formatter',
                $container->make(Config::class),
                $client
            );
        });

        $this->container->alias('flarum.formatter', Formatter::class);
        $this->container->alias('flarum.formatter', ServerlessFormatter::class);
    }

    private function registerStderrLogger(): void
    {
        $debug = filter_var(getenv('FLARUM_DEBUG') ?: 'false', FILTER_VALIDATE_BOOLEAN);
        $handler = new StreamHandler('php://stderr', $debug ? Level::Debug : Level::Info);
        $handler->setFormatter(new JsonFormatter());

        $this->container->instance('log', new Logger('flarum-serverless', [$handler]));
        $this->container->alias('log', LoggerInterface::class);
    }
}
