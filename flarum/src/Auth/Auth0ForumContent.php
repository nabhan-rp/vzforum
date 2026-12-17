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
 * Injects the VZ Account SSO button into Flarum v2.0's login/signup modals,
 * links profile & password management to `https://myaccount.vz.gay`, and handles
 * OAuth return parameters with consumer-friendly messaging.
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
            'authPath' => '/auth/oidc',
            'myAccountUrl' => $this->config->myAccountUrl(),
            'registration' => $registrationAttrs,
        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        $document->head[] = <<<'HTML'
<style id="vz-account-sso-css">
.LogInButtons .Button--vz-sso {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  width: 100%;
  font-weight: 600;
  margin-bottom: 10px;
  background: var(--primary-color, #2563eb);
  color: #fff;
  border: none;
}
.LogInButtons .Button--vz-sso:hover,
.LogInButtons .Button--vz-sso:focus {
  filter: brightness(1.08);
  color: #fff;
}
.VzAccountLink {
  display: inline-flex;
  align-items: center;
  gap: 6px;
}
</style>
HTML;

        $document->foot[] = <<<HTML
<script id="vz-account-sso-js">
(function () {
  var cfg = {$clientConfig};
  if (!cfg || !window.flarum || !flarum.reg || !window.app || !window.m) return;

  try {
    var getMod = function (path) {
      var mod = flarum.reg.get('core', path);
      return mod && (mod.default || mod);
    };

    var extendMod = flarum.reg.get('core', 'common/extend');
    var LogInButtons = getMod('forum/components/LogInButtons');
    var LogInModal = getMod('forum/components/LogInModal');
    var SessionDropdown = getMod('forum/components/SessionDropdown');
    var SettingsPage = getMod('forum/components/SettingsPage');
    var UserPage = getMod('forum/components/UserPage');
    var Button = getMod('common/components/Button');
    var LinkButton = getMod('common/components/LinkButton');

    var myAccountUrl = cfg.myAccountUrl || 'https://myaccount.vz.gay';

    if (extendMod && extendMod.extend && LogInButtons && Button) {
      extendMod.extend(LogInButtons.prototype, 'items', function (items) {
        items.add(
          'vz-account',
          m(
            Button,
            {
              className: 'Button Button--block Button--vz-sso',
              icon: 'fas fa-user-shield',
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

    if (extendMod && extendMod.extend && LogInModal) {
      extendMod.extend(LogInModal.prototype, 'footer', function (vnodes) {
        var target = Array.isArray(vnodes)
          ? vnodes
          : (vnodes && Array.isArray(vnodes.children) ? vnodes.children : null);
        if (!target) return;
        target.push(
          m(
            'p',
            { className: 'LogInModal-forgotPassword LogInModal-vzAccount' },
            m(
              'a',
              {
                href: myAccountUrl,
                target: '_blank',
                rel: 'noopener noreferrer'
              },
              'Kelola profil, keamanan & kata sandi di Akun VZ'
            )
          )
        );
      });
    }

    if (extendMod && extendMod.extend && SessionDropdown) {
      extendMod.extend(SessionDropdown.prototype, 'items', function (items) {
        items.add(
          'vz-myaccount',
          m(
            'a',
            {
              className: 'Dropdown-item VzAccountLink',
              href: myAccountUrl,
              target: '_blank',
              rel: 'noopener noreferrer'
            },
            [m('i', { className: 'icon fas fa-user-cog Button-icon' }), m('span', { className: 'Button-label' }, 'Kelola Akun VZ')]
          ),
          15
        );
      });
    }

    if (extendMod && extendMod.extend && SettingsPage && Button) {
      extendMod.extend(SettingsPage.prototype, 'accountItems', function (items) {
        if (items.has('changePassword')) {
          items.setContent(
            'changePassword',
            m(
              'a',
              {
                className: 'Button',
                href: myAccountUrl,
                target: '_blank',
                rel: 'noopener noreferrer'
              },
              'Ubah Kata Sandi di Akun VZ'
            )
          );
        }

        if (items.has('changeEmail')) {
          items.setContent(
            'changeEmail',
            m(
              'a',
              {
                className: 'Button',
                href: myAccountUrl,
                target: '_blank',
                rel: 'noopener noreferrer'
              },
              'Ubah Email & Profil di Akun VZ'
            )
          );
        }

        items.add(
          'vz-account-portal',
          m(
            'a',
            {
              className: 'Button Button--primary VzAccountLink',
              href: myAccountUrl,
              target: '_blank',
              rel: 'noopener noreferrer'
            },
            [m('i', { className: 'icon fas fa-external-link-alt Button-icon' }), m('span', { className: 'Button-label' }, 'Kelola Profil & Sandi di Akun VZ')]
          ),
          100
        );
      });
    }

    if (extendMod && extendMod.extend && UserPage && (LinkButton || Button)) {
      extendMod.extend(UserPage.prototype, 'navItems', function (items) {
        var currentUser = app.session && app.session.user;
        if (!currentUser || !this.user || currentUser.id() !== this.user.id()) return;

        items.add(
          'vz-account-settings',
          m(
            'a',
            {
              className: 'VzAccountLink',
              href: myAccountUrl,
              target: '_blank',
              rel: 'noopener noreferrer'
            },
            [m('i', { className: 'icon fas fa-id-card Button-icon' }), m('span', { className: 'Button-label' }, 'Pengaturan Profil & Sandi')]
          ),
          -5
        );
      });
    }

    var urlParams = new URLSearchParams(window.location.search);
    var hasAuthParam = urlParams.has('_flarum_auth');
    var linkedProvider = urlParams.get('_flarum_linked');
    var ssoError = urlParams.get('_sso_error') || urlParams.get('_auth0_error');

    if (hasAuthParam || linkedProvider || ssoError) {
      urlParams.delete('_flarum_auth');
      urlParams.delete('_flarum_linked');
      urlParams.delete('_sso_error');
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
        app.alerts.show({ type: 'success', dismissible: true }, 'Akun VZ Anda berhasil terhubung dengan VZ Forum.');
      }, 50);
    } else if (ssoError) {
      setTimeout(function () {
        app.alerts.show({ type: 'error', dismissible: true }, 'Proses masuk dengan Akun VZ belum dapat diselesaikan. Silakan coba kembali.');
      }, 50);
    }
  } catch (err) {
    console.error('[VZ Forum Account]', err);
  }
})();
</script>
HTML;
    }
}
