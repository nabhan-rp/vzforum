<?php

/*
 * This file is part of Flarum Serverless (based on Flarum, MIT License).
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace FlarumServerless\Cache;

use FlarumServerless\Bridge\CloudflareBindingsClient;
use Illuminate\Contracts\Cache\Store;

/**
 * Illuminate Cache Store backed by Cloudflare KV with per-request in-memory L1 cache.
 */
class KvCacheStore implements Store
{
    /** @var array<string, mixed> */
    private array $memoryL1 = [];

    public function __construct(
        private readonly CloudflareBindingsClient $client,
        private readonly string $prefix = 'flarum:cache:'
    ) {
    }

    public function get($key)
    {
        $fullKey = $this->prefix.$key;

        if (array_key_exists($fullKey, $this->memoryL1)) {
            return $this->memoryL1[$fullKey];
        }

        $raw = $this->client->kvGet($fullKey);
        if ($raw === null) {
            return null;
        }

        $value = @unserialize($raw);
        if ($value === false && $raw !== 'b:0;') {
            return null;
        }

        if (self::containsIncompleteClass($value)) {
            $this->client->kvDelete($fullKey);

            return null;
        }

        $this->memoryL1[$fullKey] = $value;

        return $value;
    }

    private static function containsIncompleteClass(mixed $value, int $depth = 0): bool
    {
        if ($value instanceof \__PHP_Incomplete_Class) {
            return true;
        }

        if (is_array($value) && $depth < 4) {
            foreach ($value as $item) {
                if (self::containsIncompleteClass($item, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    public function many(array $keys)
    {
        $results = [];
        foreach ($keys as $key) {
            $results[$key] = $this->get($key);
        }

        return $results;
    }

    public function put($key, $value, $seconds)
    {
        $fullKey = $this->prefix.$key;
        $ttl = max(60, (int) $seconds);
        $this->memoryL1[$fullKey] = $value;

        return $this->client->kvPut($fullKey, serialize($value), $ttl);
    }

    public function putMany(array $values, $seconds)
    {
        $ok = true;
        foreach ($values as $key => $value) {
            if (! $this->put($key, $value, $seconds)) {
                $ok = false;
            }
        }

        return $ok;
    }

    public function increment($key, $value = 1)
    {
        $current = (int) ($this->get($key) ?? 0);
        $next = $current + (int) $value;
        $this->forever($key, $next);

        return $next;
    }

    public function decrement($key, $value = 1)
    {
        return $this->increment($key, -(int) $value);
    }

    public function forever($key, $value)
    {
        $fullKey = $this->prefix.$key;
        $this->memoryL1[$fullKey] = $value;

        return $this->client->kvPut($fullKey, serialize($value), null);
    }

    public function touch($key, $seconds)
    {
        $current = $this->get($key);
        if ($current === null) {
            return false;
        }

        return $this->put($key, $current, (int) $seconds);
    }

    public function forget($key)
    {
        $fullKey = $this->prefix.$key;
        unset($this->memoryL1[$fullKey]);

        return $this->client->kvDelete($fullKey);
    }

    public function flush()
    {
        $this->memoryL1 = [];

        return $this->client->kvFlushPrefix($this->prefix);
    }

    public function getPrefix()
    {
        return $this->prefix;
    }
}
