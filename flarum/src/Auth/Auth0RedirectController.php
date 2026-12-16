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
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Session\Session;
use Laminas\Diactoros\Response\HtmlResponse;
use Laminas\Diactoros\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Initiates VZ Accounts OpenID Connect Authorization Code + PKCE (`S256`) login flow.
 */
class Auth0RedirectController implements RequestHandlerInterface
{
    public const TX_COOKIE = 'flarum_vz_sso_tx';
    public const TX_CACHE_PREFIX = 'vz_oidc_tx:';

    public function __construct(
        private readonly Auth0Config $config,
        private readonly UrlGenerator $url,
        private readonly Auth0CallbackController $callback,
        private readonly ?CacheRepository $cache = null
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $queryParams = $request->getQueryParams();

        // Allow `/auth/oidc` to act as both initiation endpoint and registered OIDC callback URI.
        if (isset($queryParams['code']) || isset($queryParams['error'])) {
            return $this->callback->handle($request);
        }

        if (! $this->config->isConfigured()) {
            return new HtmlResponse('Layanan masuk Akun VZ sedang tidak tersedia. Silakan coba beberapa saat lagi.', 503);
        }

        $returnTo = Auth0Config::sanitizeReturnTo($queryParams['returnTo'] ?? '/');
        $redirectUri = $this->config->redirectUri($this->url);

        $state = bin2hex(random_bytes(24));
        $codeVerifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

        $txPayload = [
            'state' => $state,
            'code_verifier' => $codeVerifier,
            'redirect_uri' => $redirectUri,
            'return_to' => $returnTo,
            'created_at' => time(),
        ];

        /** @var Session|null $session */
        $session = $request->getAttribute('session');
        if ($session !== null) {
            $session->put('vz_oidc_oauth', $txPayload);
        }

        if ($this->cache !== null) {
            try {
                $this->cache->put(self::TX_CACHE_PREFIX.$state, $txPayload, 600);
            } catch (\Throwable) {
                // Continue with session + cookie transaction persistence.
            }
        }

        $authorizeParams = [
            'response_type' => 'code',
            'client_id' => $this->config->clientId(),
            'redirect_uri' => $redirectUri,
            'scope' => $this->config->scopes(),
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
        ];

        $authorizeUrl = $this->config->authorizeEndpoint().'?'.http_build_query($authorizeParams, '', '&', PHP_QUERY_RFC3986);

        $secret = $this->config->clientSecret();
        if ($secret !== '') {
            $encoded = rtrim(strtr(base64_encode((string) json_encode($txPayload)), '+/', '-_'), '=');
            $sig = hash_hmac('sha256', $encoded, $secret);
            $cookieVal = $encoded.'.'.$sig;
        } else {
            // Browser-bound state digest used to verify KV/session transaction in PKCE-only mode.
            $cookieVal = 'pkce.'.hash('sha256', $state);
        }

        $headers = [
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
            'Set-Cookie' => sprintf(
                '%s=%s; Path=/auth; Max-Age=600; Secure; HttpOnly; SameSite=Lax',
                self::TX_COOKIE,
                $cookieVal
            ),
        ];

        return new RedirectResponse($authorizeUrl, 302, $headers);
    }
}
