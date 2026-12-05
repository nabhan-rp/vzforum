<?php

/*
 * This file is part of Flarum Serverless (based on Flarum, MIT License).
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace FlarumServerless\Session;

use Flarum\Foundation\Config;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\SessionDriverInterface;
use FlarumServerless\Bridge\CloudflareBindingsClient;
use SessionHandlerInterface;

/**
 * Flarum Session driver registering `cloudflare-kv` for stateless sessions.
 */
class KvSessionDriver implements SessionDriverInterface
{
    public function __construct(
        private readonly CloudflareBindingsClient $client
    ) {
    }

    public function build(SettingsRepositoryInterface $settings, Config $config): SessionHandlerInterface
    {
        $lifetimeMinutes = (int) ($config['session.lifetime'] ?? 120);

        return new KvSessionHandler($this->client, max(1, $lifetimeMinutes) * 60);
    }
}
