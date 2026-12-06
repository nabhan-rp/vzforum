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
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;
use Laminas\Diactoros\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Handles Auth0 OIDC callback (`/auth/auth0/callback`), exchanges authorization code + PKCE
 * verifier, retrieves `/userinfo`, and logs in or provisions the Flarum user.
 */
class Auth0CallbackController implements RequestHandlerInterface
{
    private const PROVIDER = 'auth0';

    public function __construct(
        private readonly Auth0Config $config,
        private readonly ResponseFactory $response,
        private readonly UrlGenerator $url,
        private readonly LoggerInterface $logger
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (! $this->config->isConfigured()) {
            return new RedirectResponse('/');
        }

        /** @var Session|null $session */
        $session = $request->getAttribute('session');
        $saved = $session?->pull('auth0_oauth');

        if (! is_array($saved)) {
            $saved = $this->readSignedTxCookie($request);
        }

        $returnTo = is_array($saved)
            ? Auth0Config::sanitizeReturnTo($saved['return_to'] ?? '/')
            : '/';

        $query = $request->getQueryParams();

        if (! empty($query['error'])) {
            $errCode = (string) $query['error'];
            $this->logger->warning('Auth0 OAuth returned error', [
                'error' => $errCode,
                'description' => (string) ($query['error_description'] ?? ''),
            ]);

            if ($errCode === 'access_denied') {
                return $this->withClearedTxCookie(new RedirectResponse($returnTo));
            }

            return $this->withClearedTxCookie(
                new RedirectResponse($this->appendQueryParam($returnTo, '_auth0_error', 'provider_error'))
            );
        }

        $providedState = (string) ($query['state'] ?? '');
        $expectedState = is_array($saved) ? (string) ($saved['state'] ?? '') : '';
        $codeVerifier = is_array($saved) ? (string) ($saved['code_verifier'] ?? '') : '';
        $createdAt = is_array($saved) ? (int) ($saved['created_at'] ?? 0) : 0;
        $code = trim((string) ($query['code'] ?? ''));

        if (
            $code === ''
            || $expectedState === ''
            || $providedState === ''
            || ! hash_equals($expectedState, $providedState)
            || ($createdAt > 0 && (time() - $createdAt) > 900)
        ) {
            $this->logger->warning('Auth0 OAuth state or code validation failed');

            return $this->withClearedTxCookie(
                new RedirectResponse($this->appendQueryParam($returnTo, '_auth0_error', 'invalid_state'))
            );
        }

        try {
            $callbackUrl = $this->url->to('forum')->route('auth.auth0.callback');
            $tokens = $this->exchangeCodeForTokens($code, $codeVerifier, $callbackUrl);
            $accessToken = trim((string) ($tokens['access_token'] ?? ''));

            if ($accessToken === '') {
                throw new RuntimeException('Missing access_token in Auth0 token response.');
            }

            $profile = $this->fetchUserInfo($accessToken);
            $sub = trim((string) ($profile['sub'] ?? ''));

            if ($sub === '') {
                throw new RuntimeException('Missing sub claim in Auth0 userinfo response.');
            }

            $email = strtolower(trim((string) ($profile['email'] ?? '')));
            $emailVerified = filter_var($profile['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $suggestedUsername = $this->deriveUsername($profile, $email);
            $picture = trim((string) ($profile['picture'] ?? ''));

            if ($this->config->autoRegister() && $email !== '' && $emailVerified) {
                $this->ensureAutoRegisteredUser($sub, $email, $suggestedUsername);
            }

            $authResponse = $this->response->make(
                self::PROVIDER,
                $sub,
                static function (Registration $registration) use ($email, $emailVerified, $suggestedUsername, $picture, $profile): void {
                    if ($email !== '' && $emailVerified) {
                        $registration->provideTrustedEmail($email);
                    } elseif ($email !== '') {
                        $registration->suggestEmail($email);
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
            $this->logger->error('Auth0 SSO callback failed: '.$e->getMessage(), [
                'exception' => $e::class,
            ]);

            $reason = ($this->config->clientSecret() === '' && str_contains($e->getMessage(), 'HTTP 401'))
                ? 'missing_secret'
                : 'exchange_failed';

            return $this->withClearedTxCookie(
                new RedirectResponse($this->appendQueryParam($returnTo, '_auth0_error', $reason))
            );
        }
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
        if (! is_string($raw) || ! str_contains($raw, '.')) {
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
            sprintf('%s=; Path=/auth/auth0; Max-Age=0; Secure; HttpOnly; SameSite=Lax', Auth0RedirectController::TX_COOKIE)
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
        $postFields = [
            'grant_type' => 'authorization_code',
            'client_id' => $this->config->clientId(),
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'code_verifier' => $codeVerifier,
        ];

        $clientSecret = $this->config->clientSecret();
        if ($clientSecret !== '') {
            $postFields['client_secret'] = $clientSecret;
        }

        $ch = curl_init($this->config->tokenEndpoint());
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize cURL for Auth0 token request.');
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
            throw new RuntimeException('Auth0 token cURL error: '.$curlErr);
        }

        $decoded = json_decode((string) $raw, true);
        if ($status < 200 || $status >= 300 || ! is_array($decoded)) {
            $errMsg = is_array($decoded) ? (string) ($decoded['error_description'] ?? $decoded['error'] ?? $raw) : (string) $raw;
            throw new RuntimeException('Auth0 token exchange HTTP '.$status.': '.$errMsg);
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
            throw new RuntimeException('Unable to initialize cURL for Auth0 userinfo request.');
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
            throw new RuntimeException('Auth0 userinfo cURL error: '.$curlErr);
        }

        $decoded = json_decode((string) $raw, true);
        if ($status < 200 || $status >= 300 || ! is_array($decoded)) {
            throw new RuntimeException('Auth0 userinfo HTTP '.$status);
        }

        return $decoded;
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

    private function ensureAutoRegisteredUser(string $sub, string $email, string $baseUsername): void
    {
        if (LoginProvider::logIn(self::PROVIDER, $sub) !== null) {
            return;
        }

        if (User::where('email', $email)->exists()) {
            return;
        }

        $username = $baseUsername !== '' ? $baseUsername : ('user_'.strtolower(Str::random(6)));
        $suffix = 1;
        while (User::where('username', $username)->exists()) {
            $username = substr($baseUsername, 0, 24).'_'.$suffix;
            $suffix++;
        }

        $user = User::register($username, $email, Str::random(32));
        $user->activate();
        $user->joined_at = Carbon::now();
        $user->save();

        $user->loginProviders()->create([
            'provider' => self::PROVIDER,
            'identifier' => $sub,
        ]);
    }
}
