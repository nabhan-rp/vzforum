<?php

/*
 * This file is part of Flarum Serverless (based on Flarum, MIT License).
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace FlarumServerless\Auth;

use Carbon\Carbon;
use Flarum\Forum\Auth\Registration;
use Flarum\Forum\Auth\ResponseFactory;
use Flarum\Http\UrlGenerator;
use Flarum\User\LoginProvider;
use Flarum\User\User;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;
use Laminas\Diactoros\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Handles VZ Accounts OIDC callback (`/auth/callback` & `/auth/oidc`), exchanges
 * authorization code + PKCE verifier, fetches `/oauth/userinfo`, and auto-links
 * existing Flarum member accounts by primary email or `@vz.gay` / `@imy.li` address.
 */
class Auth0CallbackController implements RequestHandlerInterface
{
    private const PROVIDER = 'vz';
    private const LEGACY_PROVIDERS = ['vz', 'oidc', 'auth0'];

    public function __construct(
        private readonly Auth0Config $config,
        private readonly ResponseFactory $response,
        private readonly UrlGenerator $url,
        private readonly LoggerInterface $logger,
        private readonly ?CacheRepository $cache = null
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (! $this->config->isConfigured()) {
            return new RedirectResponse('/');
        }

        $query = $request->getQueryParams();
        $providedState = (string) ($query['state'] ?? '');
        $saved = $this->loadAndConsumeTransaction($request, $providedState);

        $returnTo = is_array($saved)
            ? Auth0Config::sanitizeReturnTo($saved['return_to'] ?? '/')
            : '/';

        if (! empty($query['error'])) {
            $errCode = (string) $query['error'];
            $this->logger->warning('VZ Accounts OIDC returned error', [
                'error' => $errCode,
                'description' => (string) ($query['error_description'] ?? ''),
            ]);

            if ($errCode === 'access_denied') {
                return $this->withClearedTxCookie(new RedirectResponse($returnTo));
            }

            return $this->withClearedTxCookie(
                new RedirectResponse($this->appendQueryParam($returnTo, '_sso_error', 'provider_error'))
            );
        }

        $expectedState = is_array($saved) ? (string) ($saved['state'] ?? '') : '';
        $codeVerifier = is_array($saved) ? (string) ($saved['code_verifier'] ?? '') : '';
        $createdAt = is_array($saved) ? (int) ($saved['created_at'] ?? 0) : 0;
        $redirectUri = is_array($saved) && ! empty($saved['redirect_uri'])
            ? (string) $saved['redirect_uri']
            : $this->config->redirectUri($this->url);
        $code = trim((string) ($query['code'] ?? ''));

        if (
            $code === ''
            || $expectedState === ''
            || $providedState === ''
            || ! hash_equals($expectedState, $providedState)
            || ($createdAt > 0 && (time() - $createdAt) > 900)
        ) {
            $this->logger->warning('VZ Accounts OIDC state or code validation failed');

            return $this->withClearedTxCookie(
                new RedirectResponse($this->appendQueryParam($returnTo, '_sso_error', 'invalid_state'))
            );
        }

        try {
            $tokens = $this->exchangeCodeForTokens($code, $codeVerifier, $redirectUri);
            $accessToken = trim((string) ($tokens['access_token'] ?? ''));

            if ($accessToken === '') {
                throw new RuntimeException('Missing access_token in VZ Accounts token response.');
            }

            $profile = $this->fetchUserInfo($accessToken);
            $sub = trim((string) ($profile['sub'] ?? ''));

            if ($sub === '') {
                throw new RuntimeException('Missing sub claim in VZ Accounts userinfo response.');
            }

            if (is_string($tokens['id_token'] ?? null) && trim((string) $tokens['id_token']) !== '') {
                $this->validateIdTokenClaims((string) $tokens['id_token'], $sub);
            }

            $primaryEmail = strtolower(trim((string) ($profile['email'] ?? '')));
            $emailVerified = filter_var($profile['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $trustedEmails = $this->extractTrustedEmails($profile, $primaryEmail, $emailVerified);
            $canonicalEmail = $trustedEmails[0] ?? $primaryEmail;
            $suggestedUsername = $this->deriveUsername($profile, $canonicalEmail);
            $picture = trim((string) ($profile['picture'] ?? ''));

            $this->resolveAndLinkExistingMember($profile, $sub, $trustedEmails, $suggestedUsername);

            $authResponse = $this->response->make(
                self::PROVIDER,
                $sub,
                static function (Registration $registration) use ($canonicalEmail, $trustedEmails, $suggestedUsername, $picture, $profile): void {
                    if ($canonicalEmail !== '' && in_array($canonicalEmail, $trustedEmails, true)) {
                        $registration->provideTrustedEmail($canonicalEmail);
                    } elseif ($canonicalEmail !== '') {
                        $registration->suggestEmail($canonicalEmail);
                    }

                    if ($suggestedUsername !== '') {
                        $registration->suggestUsername($suggestedUsername);
                    }

                    if ($picture !== '' && str_starts_with($picture, 'https://')) {
                        $registration->provideAvatar($picture);
                    }

                    $registration->setPayload($profile);
                },
                $returnTo
            );

            return $this->withClearedTxCookie($authResponse);
        } catch (\Throwable $e) {
            $this->logger->error('VZ Accounts SSO callback failed: '.$e->getMessage(), [
                'exception' => $e::class,
            ]);

            $reason = str_contains($e->getMessage(), 'HTTP 401')
                ? 'client_auth_failed'
                : 'exchange_failed';

            return $this->withClearedTxCookie(
                new RedirectResponse($this->appendQueryParam($returnTo, '_sso_error', $reason))
            );
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadAndConsumeTransaction(ServerRequestInterface $request, string $providedState): ?array
    {
        /** @var Session|null $session */
        $session = $request->getAttribute('session');
        $saved = $session?->pull('vz_oidc_oauth');
        if (! is_array($saved)) {
            $saved = $session?->pull('auth0_oauth');
        }

        if (is_array($saved)) {
            if ($providedState !== '' && $this->cache !== null) {
                try {
                    $this->cache->forget(Auth0RedirectController::TX_CACHE_PREFIX.$providedState);
                } catch (\Throwable) {
                    // Non-fatal.
                }
            }

            return $saved;
        }

        $cookieSaved = $this->readSignedTxCookie($request);
        if (is_array($cookieSaved)) {
            if ($providedState !== '' && $this->cache !== null) {
                try {
                    $this->cache->forget(Auth0RedirectController::TX_CACHE_PREFIX.$providedState);
                } catch (\Throwable) {
                    // Non-fatal.
                }
            }

            return $cookieSaved;
        }

        if ($providedState !== '' && $this->cache !== null) {
            $cookies = $request->getCookieParams();
            $txCookie = $cookies[Auth0RedirectController::TX_COOKIE] ?? null;
            $expectedPkceCookie = 'pkce.'.hash('sha256', $providedState);
            if (is_string($txCookie) && hash_equals($expectedPkceCookie, $txCookie)) {
                try {
                    $cached = $this->cache->pull(Auth0RedirectController::TX_CACHE_PREFIX.$providedState);
                    if (is_array($cached)) {
                        return $cached;
                    }
                } catch (\Throwable) {
                    return null;
                }
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readSignedTxCookie(ServerRequestInterface $request): ?array
    {
        $secret = $this->config->clientSecret();
        if ($secret === '') {
            return null;
        }

        $cookies = $request->getCookieParams();
        $raw = $cookies[Auth0RedirectController::TX_COOKIE] ?? null;
        if (! is_string($raw) || ! str_contains($raw, '.') || str_starts_with($raw, 'pkce.')) {
            return null;
        }

        [$encoded, $sig] = explode('.', $raw, 2);
        $expectedSig = hash_hmac('sha256', $encoded, $secret);
        if (! hash_equals($expectedSig, $sig)) {
            return null;
        }

        $padded = strtr($encoded, '-_', '+/');
        $rem = strlen($padded) % 4;
        if ($rem > 0) {
            $padded .= str_repeat('=', 4 - $rem);
        }

        $json = base64_decode($padded, true);
        if ($json === false) {
            return null;
        }

        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function withClearedTxCookie(ResponseInterface $response): ResponseInterface
    {
        return $response->withAddedHeader(
            'Set-Cookie',
            sprintf('%s=; Path=/auth; Max-Age=0; Secure; HttpOnly; SameSite=Lax', Auth0RedirectController::TX_COOKIE)
        );
    }

    private function appendQueryParam(string $url, string $key, string $value): string
    {
        $sep = str_contains($url, '?') ? '&' : '?';

        return $url.$sep.rawurlencode($key).'='.rawurlencode($value);
    }

    /**
     * @return array<string, mixed>
     */
    private function exchangeCodeForTokens(string $code, string $codeVerifier, string $redirectUri): array
    {
        $clientSecret = $this->config->clientSecret();

        try {
            return $this->postTokenRequest($code, $codeVerifier, $redirectUri, $clientSecret !== '' ? $clientSecret : null);
        } catch (RuntimeException $e) {
            // In vzaccounts, confidential clients without a provisioned `client_secret_hash`
            // operate in PKCE S256 mode until rotated; retry once without client_secret only for that case.
            if ($clientSecret !== '' && str_contains($e->getMessage(), 'client_secret_hash is not configured')) {
                return $this->postTokenRequest($code, $codeVerifier, $redirectUri, null);
            }

            throw $e;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function postTokenRequest(string $code, string $codeVerifier, string $redirectUri, ?string $clientSecret): array
    {
        $postFields = [
            'grant_type' => 'authorization_code',
            'client_id' => $this->config->clientId(),
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $codeVerifier,
        ];

        if ($clientSecret !== null && $clientSecret !== '') {
            $postFields['client_secret'] = $clientSecret;
        }

        $ch = curl_init($this->config->tokenEndpoint());
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize cURL for VZ Accounts token request.');
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($postFields, '', '&', PHP_QUERY_RFC3986),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/x-www-form-urlencoded',
            ],
        ]);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);

        if ($raw === false) {
            throw new RuntimeException('VZ Accounts token cURL error: '.$curlErr);
        }

        $decoded = json_decode((string) $raw, true);
        if ($status < 200 || $status >= 300 || ! is_array($decoded)) {
            $errMsg = is_array($decoded) ? (string) ($decoded['error_description'] ?? $decoded['error'] ?? $raw) : (string) $raw;
            throw new RuntimeException('VZ Accounts token exchange HTTP '.$status.': '.$errMsg);
        }

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchUserInfo(string $accessToken): array
    {
        $ch = curl_init($this->config->userinfoEndpoint());
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize cURL for VZ Accounts userinfo request.');
        }

        curl_setopt_array($ch, [
            CURLOPT_HTTPGET => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Authorization: Bearer '.$accessToken,
            ],
        ]);

        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);

        if ($raw === false) {
            throw new RuntimeException('VZ Accounts userinfo cURL error: '.$curlErr);
        }

        $decoded = json_decode((string) $raw, true);
        if ($status < 200 || $status >= 300 || ! is_array($decoded)) {
            throw new RuntimeException('VZ Accounts userinfo HTTP '.$status);
        }

        return $decoded;
    }

    private function validateIdTokenClaims(string $idToken, string $expectedSub): void
    {
        $parts = explode('.', $idToken);
        if (count($parts) !== 3) {
            throw new RuntimeException('Malformed id_token received from VZ Accounts.');
        }

        $padded = strtr($parts[1], '-_', '+/');
        $rem = strlen($padded) % 4;
        if ($rem > 0) {
            $padded .= str_repeat('=', 4 - $rem);
        }

        $claimsJson = base64_decode($padded, true);
        $claims = is_string($claimsJson) ? json_decode($claimsJson, true) : null;
        if (! is_array($claims)) {
            throw new RuntimeException('Invalid id_token payload from VZ Accounts.');
        }

        $iss = rtrim((string) ($claims['iss'] ?? ''), '/');
        if ($iss !== '' && $iss !== $this->config->issuerBaseUrl()) {
            throw new RuntimeException('Unexpected id_token issuer.');
        }

        $tokenSub = trim((string) ($claims['sub'] ?? ''));
        if ($tokenSub !== '' && ! hash_equals($expectedSub, $tokenSub)) {
            throw new RuntimeException('id_token subject mismatch.');
        }
    }

    /**
     * Collects verified / first-party VZ email aliases in priority order so existing Flarum
     * members using either their primary email or `@vz.gay` / `@imy.li` address link seamlessly.
     *
     * @param  array<string, mixed>  $profile
     * @return array<int, string>
     */
    private function extractTrustedEmails(array $profile, string $primaryEmail, bool $emailVerified): array
    {
        $candidates = [];
        $pushEmail = static function (string $candidate) use (&$candidates): void {
            $clean = strtolower(trim($candidate));
            if ($clean === '' || ! str_contains($clean, '@') || in_array($clean, $candidates, true)) {
                return;
            }
            $candidates[] = $clean;
        };

        $isFirstPartyDomain = static fn (string $addr): bool => str_ends_with($addr, '@vz.gay') || str_ends_with($addr, '@imy.li');

        if ($primaryEmail !== '' && ($emailVerified || $isFirstPartyDomain($primaryEmail))) {
            $pushEmail($primaryEmail);
            if ($isFirstPartyDomain($primaryEmail)) {
                $local = explode('@', $primaryEmail, 2)[0];
                if ($local !== '') {
                    $pushEmail($local.'@vz.gay');
                    $pushEmail($local.'@imy.li');
                }
            }
        }

        $vzMail = strtolower(trim((string) ($profile['vz_mail'] ?? '')));
        if ($vzMail !== '' && $isFirstPartyDomain($vzMail)) {
            $local = explode('@', $vzMail, 2)[0];
            if ($local !== '') {
                $pushEmail($local.'@vz.gay');
                $pushEmail($local.'@imy.li');
            }
            $pushEmail($vzMail);
        }

        $preferredUsername = strtolower(trim((string) ($profile['preferred_username'] ?? '')));
        if ($preferredUsername !== '' && preg_match('/^[a-z0-9][a-z0-9._-]{1,31}$/', $preferredUsername) === 1) {
            $pushEmail($preferredUsername.'@vz.gay');
            $pushEmail($preferredUsername.'@imy.li');
        }

        return $candidates;
    }

    /**
     * @param  array<string, mixed>  $profile
     */
    private function deriveUsername(array $profile, string $email): string
    {
        $candidates = [
            $profile['preferred_username'] ?? null,
            $profile['nickname'] ?? null,
            $profile['name'] ?? null,
            $email !== '' ? explode('@', $email)[0] : null,
        ];

        foreach ($candidates as $candidate) {
            if (! is_string($candidate) || trim($candidate) === '') {
                continue;
            }

            $clean = preg_replace('/[^a-zA-Z0-9_-]/', '', str_replace([' ', '.'], '_', trim($candidate))) ?? '';
            $clean = trim($clean, '_-');

            if (preg_match('/^[0-9]+$/', $clean) === 1) {
                $clean = 'u_'.$clean;
            }

            if (strlen($clean) >= 3) {
                return substr($clean, 0, 26);
            }
        }

        return 'user_'.strtolower(Str::random(6));
    }

    /**
     * Links an existing Flarum member (by legacy sub or primary / `@vz.gay` email) without
     * creating duplicate accounts, or auto-provisions a new member when enabled.
     *
     * @param  array<string, mixed>  $profile
     * @param  array<int, string>  $trustedEmails
     */
    private function resolveAndLinkExistingMember(
        array $profile,
        string $sub,
        array $trustedEmails,
        string $baseUsername
    ): void {
        if (LoginProvider::logIn(self::PROVIDER, $sub) !== null) {
            return;
        }

        $candidateSubs = array_values(array_unique(array_filter([
            $sub,
            trim((string) ($profile['legacy_sub'] ?? '')),
            trim((string) ($profile['legacy_auth0_sub'] ?? '')),
        ])));

        if ($candidateSubs !== []) {
            $existingProvider = LoginProvider::query()
                ->whereIn('provider', self::LEGACY_PROVIDERS)
                ->whereIn('identifier', $candidateSubs)
                ->first();

            if ($existingProvider !== null) {
                $linkedUser = User::find($existingProvider->user_id);
                if ($linkedUser !== null) {
                    $this->attachVzProviderLink($linkedUser, $sub);

                    return;
                }
            }
        }

        if ($trustedEmails !== []) {
            $placeholders = implode(', ', array_fill(0, count($trustedEmails), '?'));
            $matchedUsers = User::query()
                ->whereRaw("LOWER(email) IN ({$placeholders})", $trustedEmails)
                ->orderBy('id', 'asc')
                ->get();

            $matchedUser = null;
            foreach ($trustedEmails as $candidateEmail) {
                $matchedUser = $matchedUsers->first(
                    static fn (User $u): bool => strtolower(trim((string) $u->email)) === $candidateEmail
                );
                if ($matchedUser !== null) {
                    break;
                }
            }

            if ($matchedUser !== null) {
                if (! $matchedUser->is_email_confirmed) {
                    $matchedUser->activate();
                    $matchedUser->save();
                }
                $this->attachVzProviderLink($matchedUser, $sub);

                return;
            }
        }

        if (! $this->config->autoRegister() || $trustedEmails === []) {
            return;
        }

        $registrationEmail = $trustedEmails[0];
        $username = $baseUsername !== '' ? $baseUsername : ('user_'.strtolower(Str::random(6)));
        $suffix = 1;
        while (User::whereRaw('LOWER(username) = ?', [strtolower($username)])->exists()) {
            $username = substr($baseUsername !== '' ? $baseUsername : 'user', 0, 24).'_'.$suffix;
            $suffix++;
        }

        $user = new User();
        $user->username = $username;
        $user->email = $registrationEmail;
        $user->password = Str::random(32);
        $user->activate();
        $user->joined_at = Carbon::now();
        $user->save();

        $this->attachVzProviderLink($user, $sub);
    }

    private function attachVzProviderLink(User $user, string $sub): void
    {
        $alreadyLinked = $user->loginProviders()
            ->where('provider', self::PROVIDER)
            ->where('identifier', $sub)
            ->exists();

        if (! $alreadyLinked) {
            $user->loginProviders()->create([
                'provider' => self::PROVIDER,
                'identifier' => $sub,
            ]);
        }
    }
}
