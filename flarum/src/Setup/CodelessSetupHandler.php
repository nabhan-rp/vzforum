<?php

/*
 * This file is part of Flarum Serverless (based on Flarum, MIT License).
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace FlarumServerless\Setup;

use FlarumServerless\Bridge\CloudflareBindingsClient;
use FlarumServerless\ServerlessSite;

/**
 * Codeless 1-step setup handler.
 *
 * When a freshly deployed Flarum Serverless instance has an empty D1 database:
 *  1. If `FLARUM_AUTO_INSTALL=true` + admin env vars are set, installs automatically with zero clicks.
 *  2. Otherwise displays a clean 1-step web setup form asking ONLY for Forum Title & Admin Account
 *     (no database host, port, username, password, or config.php permissions required!).
 */
class CodelessSetupHandler
{
    public function __construct(
        private readonly string $basePath,
        private readonly CloudflareBindingsClient $client
    ) {
    }

    /**
     * Returns true if this handler intercepted and responded to the request.
     */
    public function handleIfUninstalled(): bool
    {
        $installer = new ServerlessInstaller($this->basePath, $this->client);
        if ($installer->isInstalled()) {
            return false;
        }

        $publicUrl = ServerlessSite::detectPublicUrl();

        // Option A: Zero-click headless auto-install from environment variables / secrets.
        if (filter_var(getenv('FLARUM_AUTO_INSTALL') ?: 'false', FILTER_VALIDATE_BOOLEAN)) {
            $title = getenv('FLARUM_TITLE') ?: 'VZ Forum';
            $user = getenv('FLARUM_ADMIN_USER') ?: 'admin';
            $email = getenv('FLARUM_ADMIN_EMAIL') ?: 'admin@vz.gay';
            $pass = getenv('FLARUM_ADMIN_PASSWORD') ?: '';

            if (strlen($pass) >= 8) {
                $installer->install($title, $user, $email, $pass, $publicUrl);
                header('Location: /', true, 302);

                return true;
            }
        }

        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $error = null;

        if ($method === 'POST') {
            $title = trim((string) ($_POST['forum_title'] ?? ''));
            $username = trim((string) ($_POST['admin_username'] ?? ''));
            $email = trim((string) ($_POST['admin_email'] ?? ''));
            $password = (string) ($_POST['admin_password'] ?? '');
            $confirm = (string) ($_POST['admin_password_confirm'] ?? '');

            if ($title === '' || $username === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $error = 'Mohon isi judul forum, username admin, dan alamat email yang valid.';
            } elseif (strlen($password) < 8) {
                $error = 'Kata sandi admin minimal 8 karakter.';
            } elseif ($password !== $confirm) {
                $error = 'Konfirmasi kata sandi tidak cocok.';
            } else {
                try {
                    $result = $installer->install($title, $username, $email, $password, $publicUrl);

                    // Set Flarum remember cookie so the admin lands logged in immediately.
                    $isSecure = str_starts_with($publicUrl, 'https://');
                    setcookie('flarum_remember', $result['accessToken'], [
                        'expires' => time() + 60 * 60 * 24 * 14,
                        'path' => '/',
                        'secure' => $isSecure,
                        'httponly' => true,
                        'samesite' => 'Lax',
                    ]);

                    header('Location: /', true, 302);

                    return true;
                } catch (\Throwable $e) {
                    error_log('VZ Forum setup failed: '.$e->getMessage());
                    $error = 'Penyiapan forum belum berhasil diselesaikan. Silakan coba kembali.';
                }
            }
        }

        $this->renderSetupPage($publicUrl, $error);

        return true;
    }

    private function renderSetupPage(string $publicUrl, ?string $error): void
    {
        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store, max-age=0');

        $safeUrl = htmlspecialchars($publicUrl, ENT_QUOTES, 'UTF-8');
        $errorBanner = $error !== null
            ? '<div class="alert">'.htmlspecialchars($error, ENT_QUOTES, 'UTF-8').'</div>'
            : '';

        echo <<<HTML
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>VZ Forum — Penyiapan Awal</title>
  <style>
    :root { --primary: #2563eb; --bg: #0f172a; --card: #1e293b; --text: #f8fafc; --muted: #94a3b8; --border: #334155; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: system-ui, -apple-system, sans-serif; background: radial-gradient(circle at top, #1e293b, #0f172a); color: var(--text); min-height: 100vh; display: grid; place-items: center; padding: 24px; }
    .card { width: 100%; max-width: 460px; background: var(--card); border: 1px solid var(--border); border-radius: 16px; padding: 32px; box-shadow: 0 24px 60px rgba(0,0,0,0.45); }
    .badge { display: inline-block; font-size: 12px; font-weight: 600; color: #93c5fd; background: rgba(37,99,235,0.16); border: 1px solid rgba(37,99,235,0.35); border-radius: 999px; padding: 4px 12px; margin-bottom: 12px; }
    h1 { margin: 0 0 6px; font-size: 24px; }
    p.sub { margin: 0 0 24px; color: var(--muted); font-size: 14px; line-height: 1.5; }
    .pill { font-size: 12px; color: #86efac; background: rgba(34,197,94,0.12); border: 1px solid rgba(34,197,94,0.3); padding: 10px 12px; border-radius: 10px; margin-bottom: 20px; }
    .alert { font-size: 13px; color: #fecaca; background: rgba(239,68,68,0.16); border: 1px solid rgba(239,68,68,0.4); padding: 10px 12px; border-radius: 10px; margin-bottom: 16px; }
    label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 6px; color: #cbd5e1; }
    input { width: 100%; padding: 11px 12px; border-radius: 10px; border: 1px solid var(--border); background: #0f172a; color: var(--text); font-size: 14px; margin-bottom: 14px; }
    input:focus { outline: none; border-color: var(--primary); }
    button { width: 100%; padding: 12px; border: 0; border-radius: 10px; background: var(--primary); color: #fff; font-weight: 700; font-size: 15px; cursor: pointer; margin-top: 4px; }
    button:hover { filter: brightness(1.08); }
    .foot { margin-top: 16px; font-size: 12px; color: var(--muted); text-align: center; }
  </style>
</head>
<body>
  <main class="card">
    <span class="badge">VZ Forum</span>
    <h1>Siapkan Komunitas Anda</h1>
    <p class="sub">Lengkapi judul forum dan akun pengelola utama untuk memulai diskusi komunitas.</p>
    <div class="pill"><strong>Alamat Forum:</strong> {$safeUrl}</div>
    {$errorBanner}
    <form method="POST" action="/">
      <label for="forum_title">Judul Forum</label>
      <input id="forum_title" name="forum_title" type="text" required value="VZ Forum" placeholder="VZ Forum">

      <label for="admin_username">Username Admin</label>
      <input id="admin_username" name="admin_username" type="text" required placeholder="admin" pattern="[a-zA-Z0-9_-]{3,30}">

      <label for="admin_email">Email Admin</label>
      <input id="admin_email" name="admin_email" type="email" required placeholder="admin@vz.gay">

      <label for="admin_password">Kata Sandi Admin (minimal 8 karakter)</label>
      <input id="admin_password" name="admin_password" type="password" required minlength="8">

      <label for="admin_password_confirm">Konfirmasi Kata Sandi</label>
      <input id="admin_password_confirm" name="admin_password_confirm" type="password" required minlength="8">

      <button type="submit">Aktifkan Forum</button>
    </form>
    <p class="foot">Ekosistem Komunitas VZ &bull; <a href="https://myaccount.vz.gay" style="color:#93c5fd">Akun VZ</a></p>
  </main>
</body>
</html>
HTML;
    }
}
