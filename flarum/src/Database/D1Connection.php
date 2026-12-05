<?php

/*
 * This file is part of Flarum Serverless (based on Flarum, MIT License).
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace FlarumServerless\Database;

use Illuminate\Database\SQLiteConnection;

/**
 * Illuminate SQLiteConnection customized for Cloudflare D1.
 *
 * Inherits full Flarum 2.0 SQLite query/schema grammar compatibility while
 * preventing explicit `BEGIN`/`COMMIT`/`ROLLBACK` SQL commands forbidden by D1.
 */
class D1Connection extends SQLiteConnection
{
    public function getDriverTitle(): string
    {
        return 'Cloudflare D1 (SQLite)';
    }

    public function getDriverName(): string
    {
        // Keep 'sqlite' so Flarum 2.0 `whenSqlite()` / `unlessSqlite()` query macros match.
        return 'sqlite';
    }

    protected function executeBeginTransactionStatement(): void
    {
        // No-op on D1: D1 forbids raw SQL `BEGIN TRANSACTION` statements.
    }

    protected function performRollBack($toLevel): void
    {
        // No-op on D1 savepoint rollback to avoid SQL syntax errors on D1.
    }
}
