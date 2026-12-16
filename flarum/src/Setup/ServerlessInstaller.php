<?php

/*
 * This file is part of Flarum Serverless (based on Flarum, MIT License).
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace FlarumServerless\Setup;

use Carbon\Carbon;
use Flarum\Database\DatabaseMigrationRepository;
use Flarum\Database\Migrator;
use Flarum\Extension\Extension;
use Flarum\Extension\ExtensionManager;
use Flarum\Formatter\XsltPolyfill;
use Flarum\Foundation\Application;
use Flarum\Group\Group;
use Flarum\Install\AdminUser;
use Flarum\Install\BaseUrl;
use Flarum\Install\Steps\CreateAdminUser;
use Flarum\Install\Steps\EnableBundledExtensions;
use Flarum\Install\Steps\WriteSettings;
use Flarum\Settings\DatabaseSettingsRepository;
use FlarumServerless\Bridge\CloudflareBindingsClient;
use FlarumServerless\Database\D1Connection;
use FlarumServerless\Database\D1Pdo;
use FlarumServerless\Filesystem\R2FlysystemAdapter;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Connectors\SQLiteConnector;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use League\Flysystem\Filesystem as Flysystem;
use PDO;

/**
 * Codeless Flarum v2.0 installer that provisions D1 schema, seeds default settings,
 * creates the first administrator, enables default bundled extensions, and publishes
 * initial static assets directly to Cloudflare R2 — zero `config.php` writes required.
 */
class ServerlessInstaller
{
    public function __construct(
        private readonly string $basePath,
        private readonly CloudflareBindingsClient $client
    ) {
    }

    /**
     * Check whether Flarum has already completed first-run setup in D1 / SQLite.
     */
    public function isInstalled(): bool
    {
        try {
            $db = $this->createConnection();
            $rows = $db->select("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'settings'");
            if ($rows === []) {
                return false;
            }

            $version = $db->table('settings')->where('key', 'version')->value('value');

            return is_string($version) && $version !== '';
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Run the full codeless Flarum v2.0 installation directly against D1 + R2.
     *
     * @return array{accessToken: string, adminUsername: string, forumTitle: string}
     */
    public function install(
        string $forumTitle,
        string $adminUsername,
        string $adminEmail,
        string $adminPassword,
        string $publicUrl
    ): array {
        $db = $this->createConnection();
        $files = new Filesystem();
        $repository = new DatabaseMigrationRepository($db, 'migrations');
        $migrator = new Migrator($repository, $db, $files);

        // 1. Create migrations repository table if missing and run Flarum 2.0 core migrations.
        if (! $migrator->repositoryExists()) {
            $repository->createRepository();
        }

        $coreMigrationsPath = $this->basePath.'/vendor/flarum/core/migrations';
        $migrator->run($coreMigrationsPath);
        self::seedCoreDefaultPermissions($db);

        // 2. Seed Flarum default settings (deferring `version` commit until all steps succeed
        //    so interrupted setups remain safely resumable).
        $baseUrl = BaseUrl::fromString($publicUrl);
        $mailFrom = getenv('FLARUM_MAIL_FROM') ?: $baseUrl->toEmail('noreply');
        $mailDriver = $this->client->isLocal() ? 'log' : 'cloudflare-email';

        (new WriteSettings($db, [
            'forum_title' => $forumTitle,
            'welcome_title' => 'Selamat datang di '.$forumTitle,
            'mail_from' => $mailFrom,
            'mail_driver' => $mailDriver,
        ]))->run();
        $db->table('settings')->where('key', 'version')->delete();

        // 3. Enable Flarum's official default bundled extensions, run their migrations while
        //    `users` is still empty (avoids D1 table-rebuild foreign-key cascade issues), and sync assets to R2.
        $this->enableBundledExtensions($db, $migrator);

        // 4. Create administrator account and auto-login remember token idempotently.
        $accessToken = Str::random(40);
        $this->ensureAdminUser($db, $adminUsername, $adminEmail, $adminPassword, $accessToken);

        // 5. Publish FontAwesome, XSLT polyfill, & core public assets to R2 so Edge Worker serves them immediately.
        $this->publishStaticAssetsToR2();

        // 6. Atomically mark installation complete once schema, admin, and assets are ready.
        (new DatabaseSettingsRepository($db))->set('version', Application::VERSION);

        return [
            'accessToken' => $accessToken,
            'adminUsername' => $adminUsername,
            'forumTitle' => $forumTitle,
        ];
    }

    private function ensureAdminUser(
        ConnectionInterface $db,
        string $adminUsername,
        string $adminEmail,
        string $adminPassword,
        string $accessToken
    ): void {
        $existing = $db->table('users')
            ->where('username', $adminUsername)
            ->orWhere('email', $adminEmail)
            ->first();

        if ($existing === null) {
            $adminUser = new AdminUser($adminUsername, $adminPassword, $adminEmail);
            (new CreateAdminUser($db, $adminUser, $accessToken))->run();

            return;
        }

        $uid = (int) (is_array($existing) ? $existing['id'] : $existing->id);
        $db->table('users')->where('id', $uid)->update([
            'username' => $adminUsername,
            'email' => $adminEmail,
            'password' => password_hash($adminPassword, PASSWORD_BCRYPT),
        ]);
        $db->table('group_user')->insertOrIgnore([
            'user_id' => $uid,
            'group_id' => Group::ADMINISTRATOR_ID,
        ]);

        $db->table('access_tokens')->insert([
            'type' => 'session_remember',
            'token' => $accessToken,
            'user_id' => $uid,
            'created_at' => Carbon::now(),
            'last_activity_at' => Carbon::now(),
        ]);
    }

    private function createConnection(): ConnectionInterface
    {
        if (! $this->client->isLocal()) {
            $pdo = ($this->client->isWasm() && extension_loaded('pdo_cfd1'))
                ? new PDO('cfd1:DB')
                : new D1Pdo($this->client);

            return new D1Connection($pdo, 'cloudflare-d1', '', [
                'driver' => 'd1',
                'database' => 'cloudflare-d1',
                'prefix' => '',
                'prefix_indexes' => true,
            ]);
        }

        $dbPath = getenv('FLARUM_DB_PATH') ?: ($this->basePath.'/storage/flarum.sqlite');
        if (! is_dir(dirname($dbPath))) {
            @mkdir(dirname($dbPath), 0775, true);
        }
        if (! file_exists($dbPath)) {
            touch($dbPath);
        }

        $pdo = (new SQLiteConnector())->connect(['database' => $dbPath]);

        return new SQLiteConnection($pdo, $dbPath, '', ['driver' => 'sqlite', 'database' => $dbPath]);
    }

    private function enableBundledExtensions(ConnectionInterface $db, Migrator $migrator): void
    {
        $vendorPath = $this->basePath.'/vendor';
        $installedJson = $vendorPath.'/composer/installed.json';
        if (! file_exists($installedJson)) {
            return;
        }

        $decoded = json_decode((string) file_get_contents($installedJson), true);
        $packages = $decoded['packages'] ?? $decoded ?? [];

        $defaultIds = EnableBundledExtensions::DEFAULT_ENABLED_EXTENSIONS;
        $extensions = (new Collection($packages))
            ->filter(static fn ($pkg) => Arr::get($pkg, 'type') === 'flarum-extension' && ! empty(Arr::get($pkg, 'name')))
            ->map(static function ($pkg) use ($vendorPath): Extension {
                $path = isset($pkg['install-path'])
                    ? $vendorPath.'/composer/'.$pkg['install-path']
                    : $vendorPath.'/'.Arr::get($pkg, 'name');
                $ext = new Extension($path, $pkg);
                $ext->setVersion((string) Arr::get($pkg, 'version', '2.0.0'));

                return $ext;
            })
            ->mapWithKeys(static fn (Extension $ext) => [$ext->name => $ext]);

        $selected = $extensions
            ->filter(static fn (Extension $ext) => in_array($ext->getId(), $defaultIds, true))
            ->map(static function (Extension $ext) use ($extensions): Extension {
                $ext->calculateDependencies($extensions->map(static fn () => true)->toArray());

                return $ext;
            });

        $ordered = ExtensionManager::resolveExtensionOrder($selected->all())['valid'];

        $assetDisk = $this->buildAssetDisk();
        foreach ($ordered as $extension) {
            $extension->migrate($migrator);
            if ($assetDisk !== null) {
                $extension->copyAssetsTo($assetDisk);
            }
        }

        $enabledIds = json_encode(array_map(static fn (Extension $ext) => $ext->getId(), $ordered));
        (new DatabaseSettingsRepository($db))->set('extensions_enabled', (string) $enabledIds);
    }

    private function buildAssetDisk(): ?FilesystemAdapter
    {
        if ($this->client->isLocal()) {
            return null;
        }

        $adapter = new R2FlysystemAdapter($this->client, 'assets', '/assets');

        return new FilesystemAdapter(new Flysystem($adapter), $adapter);
    }

    private function publishStaticAssetsToR2(): void
    {
        if ($this->client->isLocal()) {
            return;
        }

        $sources = [
            $this->basePath.'/vendor/flarum/font-awesome/webfonts' => 'assets/fonts',
            $this->basePath.'/public/assets' => 'assets',
        ];

        // Publish Flarum 2.0 XSLT polyfill directory (`xslt-polyfill.min.js`) for modern browsers.
        if (class_exists(XsltPolyfill::class) && method_exists(XsltPolyfill::class, 'findSource')) {
            $xsltSourceDir = XsltPolyfill::findSource();
            if (is_string($xsltSourceDir) && is_dir($xsltSourceDir)) {
                $sources[$xsltSourceDir] = 'assets/xslt-polyfill';
            }
        }

        foreach ($sources as $dir => $targetPrefix) {
            if (! is_dir($dir)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if (! $file->isFile() || str_starts_with($file->getFilename(), '.')) {
                    continue;
                }

                $relative = ltrim(str_replace($dir, '', $file->getPathname()), '/');
                $key = $targetPrefix.'/'.$relative;
                $contents = file_get_contents($file->getPathname());
                if ($contents !== false) {
                    $this->client->r2Put($key, $contents, $this->guessMime($file->getFilename()));
                }
            }
        }
    }

    private function guessMime(string $filename): string
    {
        return match (strtolower(pathinfo($filename, PATHINFO_EXTENSION))) {
            'css' => 'text/css; charset=utf-8',
            'js', 'mjs' => 'application/javascript; charset=utf-8',
            'json', 'map' => 'application/json; charset=utf-8',
            'wasm' => 'application/wasm',
            'woff2' => 'font/woff2',
            'woff' => 'font/woff',
            'ttf' => 'font/ttf',
            'svg' => 'image/svg+xml',
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            default => 'application/octet-stream',
        };
    }

    /**
     * Re-seed Flarum v2.0 core default `group_permission` rows (`viewForum`, `startDiscussion`,
     * `discussion.reply`, `searchUsers`, etc.) that SQLite/D1 `ON DELETE CASCADE` wipes when
     * later core migrations rebuild the `groups` table.
     */
    public static function seedCoreDefaultPermissions(ConnectionInterface $db): void
    {
        $now = Carbon::now();
        $rows = [
            ['permission' => 'viewForum', 'group_id' => Group::GUEST_ID],
            ['permission' => 'startDiscussion', 'group_id' => Group::MEMBER_ID],
            ['permission' => 'discussion.reply', 'group_id' => Group::MEMBER_ID],
            ['permission' => 'searchUsers', 'group_id' => Group::MEMBER_ID],
            ['permission' => 'user.editAvatar', 'group_id' => Group::MEMBER_ID],
            ['permission' => 'discussion.hide', 'group_id' => Group::MODERATOR_ID],
            ['permission' => 'discussion.editPosts', 'group_id' => Group::MODERATOR_ID],
            ['permission' => 'discussion.hidePosts', 'group_id' => Group::MODERATOR_ID],
            ['permission' => 'discussion.rename', 'group_id' => Group::MODERATOR_ID],
            ['permission' => 'discussion.viewIpsPosts', 'group_id' => Group::MODERATOR_ID],
            ['permission' => 'user.viewLastSeenAt', 'group_id' => Group::MODERATOR_ID],
        ];

        foreach ($rows as $row) {
            if ($db->table('groups')->where('id', $row['group_id'])->doesntExist()) {
                continue;
            }

            $db->table('group_permission')->insertOrIgnore([
                'group_id' => $row['group_id'],
                'permission' => $row['permission'],
                'created_at' => $now,
            ]);
        }
    }
}
