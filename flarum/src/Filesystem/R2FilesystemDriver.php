<?php

/*
 * This file is part of Flarum Serverless (based on Flarum, MIT License).
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace FlarumServerless\Filesystem;

use Flarum\Filesystem\DriverInterface;
use Flarum\Foundation\Config;
use Flarum\Settings\SettingsRepositoryInterface;
use FlarumServerless\Bridge\CloudflareBindingsClient;
use Illuminate\Contracts\Filesystem\Cloud;
use Illuminate\Filesystem\FilesystemAdapter;
use League\Flysystem\Filesystem;

/**
 * Flarum Filesystem driver routing `flarum-assets` and `flarum-avatars` (and custom disks)
 * to Cloudflare R2 without requiring manual S3 API keys.
 */
class R2FilesystemDriver implements DriverInterface
{
    public function __construct(
        private readonly CloudflareBindingsClient $client
    ) {
    }

    public function build(
        string $diskName,
        SettingsRepositoryInterface $settings,
        Config $config,
        array $localConfig
    ): Cloud {
        $prefix = match ($diskName) {
            'flarum-assets' => 'assets',
            'flarum-avatars' => 'assets/avatars',
            default => 'disks/'.preg_replace('/[^a-zA-Z0-9_-]/', '-', $diskName),
        };

        $customPublicUrl = getenv('CF_R2_PUBLIC_URL');
        if (is_string($customPublicUrl) && $customPublicUrl !== '') {
            $publicUrl = rtrim($customPublicUrl, '/').'/'.$prefix;
        } else {
            // Served seamlessly through the Edge Worker's `/assets/*` R2 proxy with immutable caching.
            $publicUrl = $localConfig['url'] ?? (rtrim((string) $config->url(), '/').'/'.$prefix);
        }

        $adapter = new R2FlysystemAdapter($this->client, $prefix, $publicUrl);
        $flysystem = new Filesystem($adapter);

        return new FilesystemAdapter($flysystem, $adapter, [
            'url' => $publicUrl,
            'visibility' => $localConfig['visibility'] ?? 'public',
        ]);
    }
}
