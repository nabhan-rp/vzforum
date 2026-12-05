<?php

/*
 * This file is part of Flarum Serverless (based on Flarum, MIT License).
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

require __DIR__.'/vendor/autoload.php';

if (! class_exists(FlarumServerless\ServerlessSite::class, true)) {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'FlarumServerless\\';
        if (! str_starts_with($class, $prefix)) {
            return;
        }
        $file = __DIR__.'/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (file_exists($file)) {
            require $file;
        }
    });
}

return FlarumServerless\ServerlessSite::fromEnvironment(__DIR__);
