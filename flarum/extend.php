<?php

/*
 * This file is part of Flarum Serverless (based on Flarum, MIT License).
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

use Flarum\Extend;
use FlarumServerless\Auth\Auth0CallbackController;
use FlarumServerless\Auth\Auth0ForumContent;
use FlarumServerless\Auth\Auth0RedirectController;
use FlarumServerless\Filesystem\R2FilesystemDriver;
use FlarumServerless\Mail\CloudflareEmailDriver;
use FlarumServerless\ServerlessServiceProvider;
use FlarumServerless\Session\KvSessionDriver;

return [
    // Wire D1 database, KV cache, and structured stderr logging into Flarum v2.0.
    (new Extend\ServiceProvider())
        ->register(ServerlessServiceProvider::class),

    // Store compiled frontend assets (`flarum-assets`) and avatars (`flarum-avatars`) in Cloudflare R2.
    (new Extend\Filesystem())
        ->driver('cloudflare-r2', R2FilesystemDriver::class),

    // Store user sessions in Cloudflare KV so logins survive container sleep/restart.
    (new Extend\Session())
        ->driver('cloudflare-kv', KvSessionDriver::class),

    // Send transactional email via Cloudflare Worker email gateway (no sendmail required).
    (new Extend\Mail())
        ->driver('cloudflare-email', CloudflareEmailDriver::class),

    // VZ Accounts OIDC SSO routes & Login Modal integration (auto-enabled for accounts.vz.gay).
    (new Extend\Routes('forum'))
        ->get('/auth/oidc', 'auth.oidc', Auth0RedirectController::class)
        ->get('/auth/callback', 'auth.oidc.callback', Auth0CallbackController::class)
        ->get('/auth/auth0', 'auth.auth0', Auth0RedirectController::class)
        ->get('/auth/auth0/callback', 'auth.auth0.callback', Auth0CallbackController::class),

    (new Extend\Frontend('forum'))
        ->content(Auth0ForumContent::class),
];
