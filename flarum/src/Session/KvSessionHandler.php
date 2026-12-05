<?php

/*
 * This file is part of Flarum Serverless (based on Flarum, MIT License).
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace FlarumServerless\Session;

use FlarumServerless\Bridge\CloudflareBindingsClient;
use SessionHandlerInterface;

/**
 * Stateless PHP SessionHandlerInterface stored in Cloudflare KV.
 * Ensures user sessions persist seamlessly across Container sleep/wake cycles and edge isolates.
 */
class KvSessionHandler implements SessionHandlerInterface
{
    public function __construct(
        private readonly CloudflareBindingsClient $client,
        private readonly int $ttlSeconds = 7200,
        private readonly string $prefix = 'flarum:session:'
    ) {
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        $value = $this->client->kvGet($this->prefix.$id);

        return $value ?? '';
    }

    public function write(string $id, string $data): bool
    {
        return $this->client->kvPut($this->prefix.$id, $data, max(60, $this->ttlSeconds));
    }

    public function destroy(string $id): bool
    {
        return $this->client->kvDelete($this->prefix.$id);
    }

    public function gc(int $max_lifetime): int|false
    {
        // Cloudflare KV expires keys natively via expirationTtl.
        return 0;
    }
}
