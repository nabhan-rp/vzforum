<?php

/*
 * This file is part of Flarum Serverless (based on Flarum, MIT License).
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace FlarumServerless\Auth;

use Flarum\Settings\SettingsRepositoryInterface;

/**
 * Resolves Auth0 / OIDC SSO settings from Cloudflare Worker environment variables
 * (with fallback to Flarum's `settings` table in D1).
 *
 * Supports Auth0 Custom Domains (e.g. `auth.vz.gay`) out of the box.
 */
class Auth0Config
{
    public function __construct(
        private readonly SettingsRepositoryInterface $settings
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->domain() !== '' && $this->clientId() !== '';
    }

    /**
     * Normalized Auth0 tenant or custom domain without scheme or trailing slash (e.g. `auth.vz.gay`).
     */
    public function domain(): string
    {
        $raw = $this->readString('AUTH0_DOMAIN', 'auth0.domain');
        if ($raw === '') {
            return '';
        }

        $trimmed = trim($raw);
        if (str_contains($trimmed, '://')) {
            $host = parse_url($trimmed, PHP_URL_HOST);

            return is_string($host) ? strtolower(trim($host, '/')) : '';
        }

        $host = explode('/', $trimmed, 2)[0];

        return strtolower(trim($host));
    }

    public function issuerBaseUrl(): string
    {
        $domain = $this->domain();

        return $domain !== '' ? 'https://'.$domain : '';
    }

    public function authorizeEndpoint(): string
    {
        return $this->issuerBaseUrl().'/authorize';
    }

    public function tokenEndpoint(): string
    {
        return $this->issuerBaseUrl().'/oauth/token';
    }

    public function userinfoEndpoint(): string
    {
        return $this->issuerBaseUrl().'/userinfo';
    }

    public function clientId(): string
    {
        return $this->readString('AUTH0_CLIENT_ID', 'auth0.client_id');
    }

    public function clientSecret(): string
    {
        return $this->readString('AUTH0_CLIENT_SECRET', 'auth0.client_secret');
    }

    public function scopes(): string
    {
        $scopes = $this->readString('AUTH0_SCOPES', 'auth0.scopes');

        return $scopes !== '' ? $scopes : 'openid profile email';
    }

    public function buttonLabel(): string
    {
        $label = $this->readString('AUTH0_BUTTON_LABEL', 'auth0.button_label');

        return $label !== '' ? $label : 'Continue with SSO';
    }

    public function autoRegister(): bool
    {
        $raw = $this->readString('AUTH0_AUTO_REGISTER', 'auth0.auto_register');

        return filter_var($raw !== '' ? $raw : 'false', FILTER_VALIDATE_BOOLEAN);
    }

    public static function sanitizeReturnTo(mixed $candidate): string
    {
        if (! is_string($candidate)) {
            return '/';
        }

        $trimmed = trim($candidate);
        if ($trimmed === '' || ! str_starts_with($trimmed, '/') || str_starts_with($trimmed, '//')) {
            return '/';
        }

        if (str_starts_with($trimmed, '/auth/')) {
            return '/';
        }

        return $trimmed;
    }

    private function readString(string $envKey, string $settingKey): string
    {
        $envVal = getenv($envKey);
        if (is_string($envVal) && trim($envVal) !== '') {
            return trim($envVal);
        }

        $settingVal = $this->settings->get($settingKey);

        return is_string($settingVal) ? trim($settingVal) : '';
    }
}
