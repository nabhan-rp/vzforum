<?php

/*
 * This file is part of Flarum Serverless (based on Flarum, MIT License).
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

// Normalize Cloudflare reverse-proxy headers so Flarum resolves client IP and HTTPS URLs accurately.
if (! empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
    $_SERVER['REMOTE_ADDR'] = $_SERVER['HTTP_CF_CONNECTING_IP'];
}
if (
    (! empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_PROTO'])[0]) === 'https')
    || (! empty($_SERVER['HTTP_CF_VISITOR']) && str_contains((string) $_SERVER['HTTP_CF_VISITOR'], '"https"'))
) {
    $_SERVER['HTTPS'] = 'on';
    $_SERVER['SERVER_PORT'] = '443';
}

$requestPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';

// 1. Lightweight Container / Worker readiness probe (does not boot full Flarum).
if ($requestPath === '/_cf_internal/health') {
    http_response_code(200);
    header('Content-Type: application/json');
    echo json_encode(['ok' => true, 'service' => 'flarum-serverless', 'php' => PHP_VERSION]);

    return;
}

require dirname(__DIR__).'/vendor/autoload.php';

$basePath = dirname(__DIR__);
if (! class_exists(FlarumServerless\Bridge\CloudflareBindingsClient::class, true)) {
    spl_autoload_register(static function (string $class) use ($basePath): void {
        $prefix = 'FlarumServerless\\';
        if (! str_starts_with($class, $prefix)) {
            return;
        }
        $file = $basePath.'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (file_exists($file)) {
            require $file;
        }
    });
}
$bindingsClient = new FlarumServerless\Bridge\CloudflareBindingsClient();

// 2. Internal Cron Trigger endpoint for Flarum v2.0 database queue & scheduled tasks.
if ($requestPath === '/_cf_internal/cron') {
    $expectedSecret = getenv('CF_INTERNAL_SECRET') ?: '';
    $providedSecret = (string) ($_SERVER['HTTP_X_CF_INTERNAL_SECRET'] ?? '');

    if ($expectedSecret !== '' && ! hash_equals($expectedSecret, $providedSecret)) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['error' => 'Forbidden']);

        return;
    }

    $installer = new FlarumServerless\Setup\ServerlessInstaller($basePath, $bindingsClient);
    if (! $installer->isInstalled()) {
        http_response_code(200);
        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'skipped' => 'not_installed']);

        return;
    }

    $site = require $basePath.'/site.php';
    $output = new Symfony\Component\Console\Output\BufferedOutput();

    // Run due Flarum scheduled tasks and drain pending database queue jobs.
    $app = $site->bootApp();
    $artisan = new Symfony\Component\Console\Application('Flarum Serverless', Flarum\Foundation\Application::VERSION);
    $artisan->setAutoExit(false);
    foreach ($app->getConsoleCommands() as $command) {
        $artisan->add($command);
    }

    $artisan->run(new Symfony\Component\Console\Input\ArrayInput(['command' => 'schedule:run']), $output);
    $artisan->run(new Symfony\Component\Console\Input\ArrayInput([
        'command' => 'queue:work',
        '--stop-when-empty' => true,
        '--max-time' => 15,
    ]), $output);

    http_response_code(200);
    header('Content-Type: application/json');
    echo json_encode(['ok' => true, 'output' => trim($output->fetch())]);

    return;
}

// 3. Codeless First-Run Setup Wizard (auto-activates when D1 database is empty).
$setupHandler = new FlarumServerless\Setup\CodelessSetupHandler($basePath, $bindingsClient);
if ($setupHandler->handleIfUninstalled()) {
    return;
}

// 4. Standard Flarum v2.0 HTTP request handling.
$site = require $basePath.'/site.php';
$server = new Flarum\Http\Server($site);
$server->listen();
