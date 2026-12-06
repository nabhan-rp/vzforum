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
use Illuminate\Contracts\Session\Session;
use Laminas\Diactoros\Response\HtmlResponse;
use Laminas\Diactoros\Response\RedirectResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Initiates Auth0 OpenID Connect Authorization Code + PKCE (`S256`) login flow.
 */
class Auth0RedirectController implements RequestHandlerInterface
{
    public const TX_COOKIE = 'flarum_auth0_tx';

    public function __construct(
        private readonly Auth0Config $config,
        private readonly UrlGenerator $url
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        if (! $this->config->isConfigured()) {
            return new HtmlResponse('Auth0 SSO is not configured yet.', 503);
        }

        $queryParams = $request->getQueryParams();
        $returnTo = Auth0Config::sanitizeReturnTo($queryParams['returnTo'] ?? '/');

        $state = bin2hex(random_bytes(24));
        $codeVerifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
        $codeChallenge = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

        $txPayload = [
            'state' => $state,
            'code_verifier' => $codeVerifier,
            'return_to' => $returnTo,
            'created_at' => time(),
        ];

        /** @var Session|null $session */
        $session = $request->getAttribute('session');
        if ($session !== null) {
            $session->put('auth0_oauth', $txPayload);
        }

        $callbackUrl = $this->url->to('forum')->route('auth.auth0.callback');

        $authorizeParams = [
            'response_type' => 'code',
            'client_id' => $this->config->clientId(),
            'redirect_uri' => $callbackUrl,
            'scope' => $this->config->scopes(),
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
        ];

        $authorizeUrl = $this->config->authorizeEndpoint().'?'.http_build_query($authorizeParams, '', '&', PHP_QUERY_RFC3986);

        $headers = [
            'Cache-Control' => 'no-store, no-cache, must-revalidate, private',
        ];

        // When Client Secret is configured, also attach an HMAC-signed HttpOnly transient cookie
        // so OAuth state survives even if the session cookie was rotated or cleared mid-flow.
        $secret = $this->config->clientSecret();
        if ($secret !== '') {
            $encoded = rtrim(strtr(base64_encode((string) json_encode($txPayload)), '+/', '-_'), '=');
            $sig = hash_hmac('sha256', $encoded, $secret);
            $cookieVal = $encoded.'.'.$sig;
            $headers['Set-Cookie'] = sprintf(
                '%s=%s; Path=/auth/auth0; Max-Age=600; Secure; HttpOnly; SameSite=Lax',
                self::TX_COOKIE,
                $cookieVal
            );
        }

        return new RedirectResponse($authorizeUrl, 302, $headers);
    }
}
