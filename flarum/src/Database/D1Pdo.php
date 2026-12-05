<?php

/*
 * This file is part of Flarum Serverless (based on Flarum, MIT License).
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace FlarumServerless\Database;

use FlarumServerless\Bridge\CloudflareBindingsClient;
use PDO;
use PDOException;
use PDOStatement;
use ReturnTypeWillChange;

/**
 * PDO-compatible driver backed by Cloudflare D1 (SQLite semantics).
 *
 * Bridges Illuminate's SQLiteConnection to Cloudflare D1 seamlessly in both:
 *  - Cloudflare Containers (via Worker outbound HTTP intercept gateway)
 *  - Pure Cloudflare Workers (via `pdo_cfd1` or `cfbindings` JSPI bridge)
 *
 * Important D1 behavior:
 * Cloudflare D1 rejects explicit `BEGIN TRANSACTION` / `COMMIT` / `ROLLBACK` / `SAVEPOINT`
 * SQL statements over prepared queries. This PDO implementation absorbs transaction
 * lifecycle calls safely in-process so Flarum 2.0 migrations and Eloquent transactions work
 * without failing on D1.
 */
class D1Pdo extends PDO
{
    private int $transactionDepth = 0;
    private int $lastInsertRowId = 0;
    private int $defaultFetchMode = PDO::FETCH_ASSOC;

    /** @var array<int, mixed> */
    private array $attributes = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_CASE => PDO::CASE_NATURAL,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ];

    public function __construct(
        private readonly CloudflareBindingsClient $client
    ) {
        // Intentionally do NOT call parent::__construct() — no local C PDO driver needed.
    }

    public function getClient(): CloudflareBindingsClient
    {
        return $this->client;
    }

    public function setLastInsertId(int $id): void
    {
        if ($id > 0) {
            $this->lastInsertRowId = $id;
        }
    }

    #[ReturnTypeWillChange]
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return new D1PdoStatement($this, $query, $this->defaultFetchMode);
    }

    #[ReturnTypeWillChange]
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $stmt = new D1PdoStatement($this, $query, $fetchMode ?? $this->defaultFetchMode);
        $stmt->execute();

        if ($fetchMode !== null) {
            $stmt->setFetchMode($fetchMode, ...$fetchModeArgs);
        }

        return $stmt;
    }

    #[ReturnTypeWillChange]
    public function exec(string $statement): int|false
    {
        if (self::isTransactionControlSql($statement) || self::isUnsupportedD1Statement($statement)) {
            return 0;
        }

        try {
            $res = $this->client->d1Query($statement);
            $meta = $res['meta'] ?? [];
            if (isset($meta['last_row_id'])) {
                $this->setLastInsertId((int) $meta['last_row_id']);
            }

            return (int) ($meta['changes'] ?? 0);
        } catch (\Throwable $e) {
            throw new PDOException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    #[ReturnTypeWillChange]
    public function beginTransaction(): bool
    {
        $this->transactionDepth++;

        return true;
    }

    #[ReturnTypeWillChange]
    public function commit(): bool
    {
        if ($this->transactionDepth > 0) {
            $this->transactionDepth--;
        }

        return true;
    }

    #[ReturnTypeWillChange]
    public function rollBack(): bool
    {
        if ($this->transactionDepth > 0) {
            $this->transactionDepth--;
        }

        return true;
    }

    #[ReturnTypeWillChange]
    public function inTransaction(): bool
    {
        return $this->transactionDepth > 0;
    }

    #[ReturnTypeWillChange]
    public function lastInsertId(?string $name = null): string|false
    {
        return (string) $this->lastInsertRowId;
    }

    #[ReturnTypeWillChange]
    public function quote(string $string, int $type = PDO::PARAM_STR): string|false
    {
        return "'".str_replace("'", "''", $string)."'";
    }

    #[ReturnTypeWillChange]
    public function setAttribute(int $attribute, mixed $value): bool
    {
        $this->attributes[$attribute] = $value;
        if ($attribute === PDO::ATTR_DEFAULT_FETCH_MODE && is_int($value)) {
            $this->defaultFetchMode = $value;
        }

        return true;
    }

    #[ReturnTypeWillChange]
    public function getAttribute(int $attribute): mixed
    {
        if ($attribute === PDO::ATTR_DRIVER_NAME) {
            return 'sqlite';
        }

        if ($attribute === PDO::ATTR_SERVER_VERSION || $attribute === PDO::ATTR_CLIENT_VERSION) {
            return '3.45.0';
        }

        return $this->attributes[$attribute] ?? null;
    }

    public static function isTransactionControlSql(string $sql): bool
    {
        $trimmed = ltrim($sql);

        return preg_match('/^(BEGIN(\s+(DEFERRED|IMMEDIATE|EXCLUSIVE))?(\s+TRANSACTION)?|COMMIT(\s+TRANSACTION)?|END(\s+TRANSACTION)?|ROLLBACK(\s+TRANSACTION)?(\s+TO\s+.*)?|SAVEPOINT\s+.*|RELEASE(\s+SAVEPOINT)?\s+.*)\s*;?$/i', $trimmed) === 1;
    }

    /**
     * Detect low-level SQLite administrative statements blocked by Cloudflare D1 (`SQLITE_AUTH`),
     * such as `PRAGMA writable_schema = ON/OFF` and direct `UPDATE sqlite_master` hacks in legacy
     * SQLite migrations (whose foreign keys are already created natively by Laravel 11/12 table rebuilds).
     */
    public static function isUnsupportedD1Statement(string $sql): bool
    {
        $trimmed = ltrim($sql);

        if (preg_match('/^PRAGMA\s+(?:main\.)?(?:writable_schema|journal_mode|wal_checkpoint|synchronous|locking_mode|mmap_size|page_size|cache_size|auto_vacuum)\b/i', $trimmed) === 1) {
            return true;
        }

        if (preg_match('/^PRAGMA\s+(?:main\.)?schema_version\s*=/i', $trimmed) === 1) {
            return true;
        }

        if (preg_match('/^(?:UPDATE|DELETE\s+FROM|INSERT\s+(?:OR\s+\w+\s+)?INTO)\s+["`\[]?(?:main\.)?sqlite_(?:master|schema)["`\]]?\b/i', $trimmed) === 1) {
            return true;
        }

        if (preg_match('/^VACUUM\b/i', $trimmed) === 1) {
            return true;
        }

        return false;
    }
}
