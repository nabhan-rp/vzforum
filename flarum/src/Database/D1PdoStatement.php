<?php

/*
 * This file is part of Flarum Serverless (based on Flarum, MIT License).
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

declare(strict_types=1);

namespace FlarumServerless\Database;

use ArrayIterator;
use Iterator;
use PDO;
use PDOException;
use PDOStatement;
use ReturnTypeWillChange;

/**
 * PDOStatement implementation translating bound parameters and result sets for Cloudflare D1.
 */
class D1PdoStatement extends PDOStatement
{
    /** @var array<int|string, mixed> */
    private array $boundValues = [];

    /** @var array<int, array<string, mixed>> */
    private array $rows = [];

    private int $cursor = 0;
    private int $affectedRows = 0;
    private int $fetchMode;
    private mixed $fetchArgument = null;

    /** @var array<int, mixed> */
    private array $fetchConstructorArgs = [];

    public function __construct(
        private readonly D1Pdo $pdo,
        private readonly string $sql,
        int $defaultFetchMode = PDO::FETCH_ASSOC
    ) {
        $this->fetchMode = $defaultFetchMode;
    }

    #[ReturnTypeWillChange]
    public function bindValue(string|int $param, mixed $value, int $type = PDO::PARAM_STR): bool
    {
        $this->boundValues[$param] = $this->castParam($value, $type);

        return true;
    }

    #[ReturnTypeWillChange]
    public function bindParam(
        string|int $param,
        mixed &$var,
        int $type = PDO::PARAM_STR,
        int $maxLength = 0,
        mixed $driverOptions = null
    ): bool {
        $this->boundValues[$param] = &$var;

        return true;
    }

    #[ReturnTypeWillChange]
    public function execute(?array $params = null): bool
    {
        $this->rows = [];
        $this->cursor = 0;
        $this->affectedRows = 0;

        if (D1Pdo::isTransactionControlSql($this->sql) || D1Pdo::isUnsupportedD1Statement($this->sql)) {
            return true;
        }

        // Virtualize sqlite_version() check if D1 proxy doesn't expose it directly or keep live query.
        [$normalizedSql, $positionalParams] = $this->compileQuery($params);

        try {
            $response = $this->pdo->getClient()->d1Query($normalizedSql, $positionalParams);
            $this->rows = $response['results'] ?? [];
            $meta = $response['meta'] ?? [];
            $this->affectedRows = (int) ($meta['changes'] ?? count($this->rows));

            if (isset($meta['last_row_id'])) {
                $this->pdo->setLastInsertId((int) $meta['last_row_id']);
            }

            return true;
        } catch (\Throwable $e) {
            throw new PDOException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }

    #[ReturnTypeWillChange]
    public function setFetchMode(int $mode, mixed ...$args): bool
    {
        $this->fetchMode = $mode;
        $this->fetchArgument = $args[0] ?? null;
        $this->fetchConstructorArgs = isset($args[1]) && is_array($args[1]) ? $args[1] : [];

        return true;
    }

    #[ReturnTypeWillChange]
    public function fetch(
        int $mode = PDO::FETCH_DEFAULT,
        int $cursorOrientation = PDO::FETCH_ORI_NEXT,
        int $cursorOffset = 0
    ): mixed {
        if (! isset($this->rows[$this->cursor])) {
            return false;
        }

        $row = $this->rows[$this->cursor++];
        $effectiveMode = $mode === PDO::FETCH_DEFAULT ? $this->fetchMode : $mode;

        return $this->formatRow($row, $effectiveMode, $this->fetchArgument);
    }

    #[ReturnTypeWillChange]
    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $effectiveMode = $mode === PDO::FETCH_DEFAULT ? $this->fetchMode : $mode;
        $fetchArg = $args[0] ?? $this->fetchArgument;
        $output = [];

        while ($this->cursor < count($this->rows)) {
            $row = $this->rows[$this->cursor++];
            $output[] = $this->formatRow($row, $effectiveMode, $fetchArg);
        }

        return $output;
    }

    #[ReturnTypeWillChange]
    public function fetchColumn(int $column = 0): mixed
    {
        if (! isset($this->rows[$this->cursor])) {
            return false;
        }

        $row = array_values($this->rows[$this->cursor++]);

        return $row[$column] ?? false;
    }

    #[ReturnTypeWillChange]
    public function rowCount(): int
    {
        return $this->affectedRows;
    }

    #[ReturnTypeWillChange]
    public function columnCount(): int
    {
        return isset($this->rows[0]) ? count($this->rows[0]) : 0;
    }

    #[ReturnTypeWillChange]
    public function closeCursor(): bool
    {
        $this->cursor = count($this->rows);

        return true;
    }

    #[ReturnTypeWillChange]
    public function getIterator(): Iterator
    {
        return new ArrayIterator($this->fetchAll());
    }

    /**
     * Converts named placeholders (`:name`) into positional `?` placeholders supported by D1.
     *
     * @param  array<int|string, mixed>|null  $executeParams
     * @return array{0: string, 1: array<int, mixed>}
     */
    private function compileQuery(?array $executeParams): array
    {
        $values = $executeParams !== null ? $executeParams : $this->boundValues;

        if ($values === []) {
            return [$this->sql, []];
        }

        // Check if we have named placeholders like :foo
        $hasNamed = false;
        foreach (array_keys($values) as $k) {
            if (is_string($k)) {
                $hasNamed = true;
                break;
            }
        }

        if (! $hasNamed) {
            // PDO 1-indexed bindValue(1, ...) or 0-indexed execute([...])
            ksort($values);

            return [$this->sql, array_map([$this, 'normalizeD1Value'], array_values($values))];
        }

        $ordered = [];
        $compiledSql = preg_replace_callback('/:([a-zA-Z0-9_]+)/', function (array $match) use ($values, &$ordered): string {
            $full = $match[0];
            $bare = $match[1];

            if (array_key_exists($full, $values)) {
                $ordered[] = $this->normalizeD1Value($values[$full]);
            } elseif (array_key_exists($bare, $values)) {
                $ordered[] = $this->normalizeD1Value($values[$bare]);
            } else {
                $ordered[] = null;
            }

            return '?';
        }, $this->sql) ?? $this->sql;

        return [$compiledSql, $ordered];
    }

    private function normalizeD1Value(mixed $value): mixed
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }

        if ($value === null || is_int($value) || is_float($value) || is_string($value)) {
            return $value;
        }

        return (string) $value;
    }

    private function castParam(mixed $value, int $type): mixed
    {
        if ($value === null || $type === PDO::PARAM_NULL) {
            return null;
        }

        return match ($type) {
            PDO::PARAM_INT => (int) $value,
            PDO::PARAM_BOOL => $value ? 1 : 0,
            default => (string) $value,
        };
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function formatRow(array $row, int $mode, mixed $arg = null): mixed
    {
        $baseMode = $mode & 0xFFFF;

        return match ($baseMode) {
            PDO::FETCH_NUM => array_values($row),
            PDO::FETCH_BOTH => array_merge($row, array_values($row)),
            PDO::FETCH_OBJ => (object) $row,
            PDO::FETCH_COLUMN => array_values($row)[is_int($arg) ? $arg : 0] ?? null,
            PDO::FETCH_CLASS => $this->hydrateClass($row, is_string($arg) ? $arg : \stdClass::class),
            default => $row,
        };
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function hydrateClass(array $row, string $className): object
    {
        $instance = new $className(...$this->fetchConstructorArgs);
        foreach ($row as $key => $val) {
            $instance->{$key} = $val;
        }

        return $instance;
    }
}
