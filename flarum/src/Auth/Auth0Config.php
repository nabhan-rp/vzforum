<?php

/*
 * This file is part of Flarum Serverless (based on Flarum, MIT License).
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace FlarumServerless\Auth;

use Flarum\Http\UrlGenerator;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Contracts\Cache\Repository as CacheRepository;

/**
 * Resolves VZ Accounts OIDC settings (`https://accounts.vz.gay`) from environment
 * variables (with fallback to Flarum's `settings` table) and OIDC Discovery.
 */
class Auth0Config
{
    public const DEFAULT_ISSUER_HOST = 'accounts.vz.gay';
    public const DEFAULT_CLIENT_ID = 'vzforum';
    public const LEGACY_AUTH0_CLIENT_ID = 'bhUmdBGTt9Tw39USPrbjhmnfR2f0zaJt';
    public const DEFAULT_MYACCOUNT_URL = 'https://myaccount.vz.gay';
    private const DISCOVERY_CACHE_KEY = 'vz_oidc:discovery:';

    /** @var array<string, array<string, mixed>> */
    private array $memoryDiscoveryCache = [];

    public function __construct(
        private readonly SettingsRepositoryInterface $settings,
        private readonly ?CacheRepository $cache = null
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->domain() !== '' && $this->clientId() !== '';
    }

    /**
     * Normalized OIDC issuer host without scheme or trailing slash (defaults to `accounts.vz.gay`).
     */
    public function domain(): string
    {
        $raw = $this->readFirstNonEmpty([
            ['VZ_ACCOUNTS_ISSUER', 'vz_oidc.issuer'],
            ['AUTH0_DOMAIN', 'auth0.domain'],
        ]);

        if ($raw === '') {
            return self::DEFAULT_ISSUER_HOST;
        }

        $trimmed = trim($raw);
        if (str_contains($trimmed, '://')) {
            $host = parse_url($trimmed, PHP_URL_HOST);

            return is_string($host) && $host !== '' ? strtolower(trim($host, '/')) : self::DEFAULT_ISSUER_HOST;
        }

        $host = explode('/', $trimmed, 2)[0];
        $normalized = strtolower(trim($host));

        return $normalized !== '' ? $normalized : self::DEFAULT_ISSUER_HOST;
    }

    public function issuerBaseUrl(): string
    {
        $domain = $this->domain();

        return $domain !== '' ? 'https://'.$domain : '';
    }

    public function discoveryEndpoint(): string
    {
        return $this->issuerBaseUrl().'/.well-known/openid-configuration';
    }

    public function authorizeEndpoint(): string
    {
        $discovered = $this->discoverEndpoint('authorization_endpoint');

        return $discovered ?? ($this->issuerBaseUrl().'/oauth/authorize');
    }

    public function tokenEndpoint(): string
    {
        $discovered = $this->discoverEndpoint('token_endpoint');

        return $discovered ?? ($this->issuerBaseUrl().'/oauth/token');
    }

    public function userinfoEndpoint(): string
    {
        $discovered = $this->discoverEndpoint('userinfo_endpoint');

        return $discovered ?? ($this->issuerBaseUrl().'/oauth/userinfo');
    }

    public function endSessionEndpoint(): string
    {
        $discovered = $this->discoverEndpoint('end_session_endpoint');

        return $discovered ?? ($this->issuerBaseUrl().'/oauth/logout');
    }

    public function clientId(): string
    {
        $configured = $this->readFirstNonEmpty([
            ['VZ_OIDC_CLIENT_ID', 'vz_oidc.client_id'],
            ['AUTH0_CLIENT_ID', 'auth0.client_id'],
        ]);

        if ($configured === '' || ($this->domain() === self::DEFAULT_ISSUER_HOST && $configured === self::LEGACY_AUTH0_CLIENT_ID)) {
            return self::DEFAULT_CLIENT_ID;
        }

        return $configured;
    }

    public function clientSecret(): string
    {
        $vzSecret = $this->readFirstNonEmpty([
            ['VZ_OIDC_CLIENT_SECRET', 'vz_oidc.client_secret'],
        ]);

        if ($vzSecret !== '' || $this->domain() === self::DEFAULT_ISSUER_HOST) {
            return $vzSecret;
        }

        return $this->readFirstNonEmpty([
            ['AUTH0_CLIENT_SECRET', 'auth0.client_secret'],
        ]);
    }

    public function scopes(): string
    {
        $scopes = $this->readFirstNonEmpty([
            ['VZ_OIDC_SCOPES', 'vz_oidc.scopes'],
            ['AUTH0_SCOPES', 'auth0.scopes'],
        ]);

        return $scopes !== '' ? $scopes : 'openid profile email';
    }

    public function buttonLabel(): string
    {
        $label = $this->readFirstNonEmpty([
            ['VZ_OIDC_BUTTON_LABEL', 'vz_oidc.button_label'],
            ['AUTH0_BUTTON_LABEL', 'auth0.button_label'],
        ]);

        if ($label === '' || $label === 'Continue with VZ Social' || $label === 'Continue with SSO') {
            return 'Masuk dengan Akun VZ';
        }

        return $label;
    }

    public function autoRegister(): bool
    {
        $raw = $this->readFirstNonEmpty([
            ['VZ_OIDC_AUTO_REGISTER', 'vz_oidc.auto_register'],
            ['AUTH0_AUTO_REGISTER', 'auth0.auto_register'],
        ]);

        if ($raw === '') {
            return $this->domain() === self::DEFAULT_ISSUER_HOST;
        }

        return filter_var($raw, FILTER_VALIDATE_BOOLEAN);
    }

    public function myAccountUrl(): string
    {
        $raw = $this->readFirstNonEmpty([
            ['VZ_MYACCOUNT_URL', 'vz_oidc.myaccount_url'],
        ]);

        if ($raw === '') {
            return self::DEFAULT_MYACCOUNT_URL;
        }

        $trimmed = rtrim(trim($raw), '/');

        return str_starts_with($trimmed, 'https://') ? $trimmed : self::DEFAULT_MYACCOUNT_URL;
    }

    public function redirectUri(UrlGenerator $url): string
    {
        $override = $this->readFirstNonEmpty([
            ['VZ_OIDC_REDIRECT_URI', 'vz_oidc.redirect_uri'],
        ]);

        if ($override !== '' && str_starts_with($override, 'https://')) {
            return $override;
        }

        return $url->to('forum')->route('auth.oidc.callback');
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

    private function discoverEndpoint(string $claim): ?string
    {
        $doc = $this->loadDiscoveryDocument();
        $value = $doc[$claim] ?? null;
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if (! str_starts_with($trimmed, 'https://')) {
            return null;
        }

        $endpointHost = strtolower((string) parse_url($trimmed, PHP_URL_HOST));
        if ($endpointHost === '' || $endpointHost !== $this->domain()) {
            return null;
        }

        return $trimmed;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadDiscoveryDocument(): array
    {
        $issuer = $this->issuerBaseUrl();
        if ($issuer === '') {
            return [];
        }

        if (isset($this->memoryDiscoveryCache[$issuer])) {
            return $this->memoryDiscoveryCache[$issuer];
        }

        $cacheKey = self::DISCOVERY_CACHE_KEY.hash('sha256', $issuer);
        if ($this->cache !== null) {
            try {
                $cached = $this->cache->get($cacheKey);
                if (is_array($cached) && ! empty($cached['authorization_endpoint'])) {
                    $this->memoryDiscoveryCache[$issuer] = $cached;

                    return $cached;
                }
            } catch (\Throwable) {
                // Ignore transient cache lookup errors and fall back to HTTP/default.
            }
        }

        if (! function_exists('curl_init')) {
            return $this->memoryDiscoveryCache[$issuer] = [];
        }

        $ch = @curl_init($this->discoveryEndpoint());
        if ($ch === false) {
            return $this->memoryDiscoveryCache[$issuer] = [];
        }

        curl_setopt_array($ch, [
            CURLOPT_HTTPGET => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ]);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if (! is_string($raw) || $status < 200 || $status >= 300) {
            return $this->memoryDiscoveryCache[$issuer] = [];
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded) || empty($decoded['authorization_endpoint'])) {
            return $this->memoryDiscoveryCache[$issuer] = [];
        }

        $this->memoryDiscoveryCache[$issuer] = $decoded;
        if ($this->cache !== null) {
            try {
                $this->cache->put($cacheKey, $decoded, 3600);
            } catch (\Throwable) {
                // Non-fatal if cache store write fails.
            }
        }

        return $decoded;
    }

    /**
     * @param  array<int, array{0: string, 1: string}>  $pairs
     */
    private function readFirstNonEmpty(array $pairs): string
    {
        foreach ($pairs as [$envKey, $settingKey]) {
            $val = $this->readString($envKey, $settingKey);
            if ($val !== '') {
                return $val;
            }
        }

        return '';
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
