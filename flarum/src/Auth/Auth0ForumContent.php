<?php

/*
 * This file is part of Flarum Serverless (based on Flarum, MIT License).
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace FlarumServerless\Auth;

use Flarum\Frontend\Document;
use Flarum\User\RegistrationToken;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Injects the Auth0 SSO button into Flarum v2.0's `LogInModal` / `SignUpModal`
 * and handles `_flarum_auth` / `_flarum_linked` / `_auth0_error` OAuth return parameters
 * without requiring a custom Webpack bundle rebuild.
 */
class Auth0ForumContent
{
    public function __construct(
        private readonly Auth0Config $config
    ) {
    }

    public function __invoke(Document $document, ServerRequestInterface $request): void
    {
        if (! $this->config->isConfigured()) {
            return;
        }

        $query = $request->getQueryParams();
        $registrationAttrs = null;

        if (! empty($query['_flarum_auth']) && is_string($query['_flarum_auth'])) {
            try {
                $token = RegistrationToken::validOrFail($query['_flarum_auth']);
                $userAttrs = is_array($token->user_attributes) ? $token->user_attributes : [];
                $suggested = is_array($token->payload['suggested'] ?? null) ? $token->payload['suggested'] : [];

                $providedKeys = array_values(array_filter(
                    array_keys($userAttrs),
                    static fn (string $k): bool => ! in_array($k, ['avatar_url', 'avatar_url_2x', 'avatar_url_3x'], true)
                ));

                $registrationAttrs = [
                    'token' => $token->token,
                    'username' => (string) ($userAttrs['username'] ?? $suggested['username'] ?? ''),
                    'email' => (string) ($userAttrs['email'] ?? $suggested['email'] ?? ''),
                    'provided' => $providedKeys,
                ];
            } catch (\Throwable) {
                $registrationAttrs = null;
            }
        }

        $clientConfig = json_encode([
            'label' => $this->config->buttonLabel(),
            'authPath' => '/auth/auth0',
            'registration' => $registrationAttrs,
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        $document->head[] = <<<'HTML'
<style id="flarum-auth0-sso-css">
.LogInButtons .Button--auth0 {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  width: 100%;
  font-weight: 600;
  margin-bottom: 10px;
  background: var(--primary-color, #4d698e);
  color: #fff;
  border: none;
}
.LogInButtons .Button--auth0:hover,
.LogInButtons .Button--auth0:focus {
  filter: brightness(1.08);
  color: #fff;
}
</style>
HTML;

        $document->foot[] = <<<HTML
<script id="flarum-auth0-sso-js">
(function () {
  var cfg = {$clientConfig};
  if (!cfg || !window.flarum || !flarum.reg || !window.app || !window.m) return;

  try {
    var extendMod = flarum.reg.get('core', 'common/extend');
    var LogInButtonsMod = flarum.reg.get('core', 'forum/components/LogInButtons');
    var ButtonMod = flarum.reg.get('core', 'common/components/Button');
    var LogInButtons = LogInButtonsMod && (LogInButtonsMod.default || LogInButtonsMod);
    var Button = ButtonMod && (ButtonMod.default || ButtonMod);

    if (extendMod && extendMod.extend && LogInButtons && Button) {
      extendMod.extend(LogInButtons.prototype, 'items', function (items) {
        items.add(
          'auth0',
          m(
            Button,
            {
              className: 'Button Button--block Button--auth0',
              icon: 'fas fa-shield-alt',
              onclick: function (e) {
                if (e && e.preventDefault) e.preventDefault();
                var baseUrl = app.forum.attribute('baseUrl') || '';
                var returnTo = window.location.pathname + window.location.search;
                window.location.href = baseUrl + cfg.authPath + '?returnTo=' + encodeURIComponent(returnTo);
              }
            },
            cfg.label
          ),
          100
        );
      });
    }

    var urlParams = new URLSearchParams(window.location.search);
    var hasAuthParam = urlParams.has('_flarum_auth');
    var linkedProvider = urlParams.get('_flarum_linked');
    var authError = urlParams.get('_auth0_error');

    if (hasAuthParam || linkedProvider || authError) {
      urlParams.delete('_flarum_auth');
      urlParams.delete('_flarum_linked');
      urlParams.delete('_auth0_error');
      var cleanUrl = window.location.pathname + (urlParams.toString() ? '?' + urlParams.toString() : '') + window.location.hash;
      window.history.replaceState({}, '', cleanUrl);
    }

    if (cfg.registration && cfg.registration.token) {
      setTimeout(function () {
        app.modal.show(
          function () { return flarum.reg.asyncModuleImport('flarum/forum/components/SignUpModal'); },
          cfg.registration
        );
      }, 50);
    } else if (linkedProvider) {
      setTimeout(function () {
        app.alerts.show({ type: 'success', dismissible: true }, 'SSO account linked successfully.');
      }, 50);
    } else if (authError) {
      var errText = authError === 'missing_secret'
        ? 'SSO configuration incomplete: AUTH0_CLIENT_SECRET secret is not set on the Worker yet.'
        : 'SSO sign-in could not be completed (' + authError + '). Please try again.';
      setTimeout(function () {
        app.alerts.show({ type: 'error', dismissible: true }, errText);
      }, 50);
    }
  } catch (err) {
    console.error('[Auth0 SSO]', err);
  }
})();
</script>
HTML;
    }
}
