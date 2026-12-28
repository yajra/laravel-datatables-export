<?php

declare(strict_types=1);

namespace Yajra\DataTables\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Builder;
use Illuminate\Database\SqlServerConnection;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Throwable;

/**
 * A table of a query. The columns and the primary key are empty when the table cannot be looked up.
 */
class QueryTable
{
    public readonly string $name;

    public readonly ?string $alias;

    public function __construct(protected ConnectionInterface $connection, string $from)
    {
        // Same as Laravel, a table name may have spaces so an alias always needs the "as".
        $segments = preg_split('/\s+as\s+/i', $from) ?: [$from];

        $this->name = $segments[0];
        $this->alias = $segments[1] ?? null;
    }

    /**
     * Add the alias or the name of the table to the column.
     */
    public function qualify(string $column): string
    {
        // Laravel adds the table prefix to the first segment, which is the schema for a schema-qualified column.
        $hasPrefix = $this->connection instanceof Connection && $this->connection->getTablePrefix() !== '';
        // SQL Server allows a server name for a table, but not for a column.
        $hasServer = substr_count($this->name, '.') > 2;
        $name = $hasPrefix || $hasServer ? Str::afterLast($this->name, '.') : $this->name;

        return ($this->alias ?? $name).'.'.$column;
    }

    /**
     * Get the columns that identify a row of the table.
     *
     * @return array<int, string>
     */
    public function keys(mixed $modelKey = null): array
    {
        $modelKeys = is_string($modelKey) && $modelKey !== '' ? [$modelKey] : [];

        try {
            $schema = $this->schema();
            $table = $schema ? $this->find($schema) : null;
            if (! $schema || $table === null) {
                return $modelKeys;
            }

            // A model of a database view may keep the default key name without having the column.
            if ($modelKeys !== [] && ! $schema->hasColumn($table, $modelKeys[0])) {
                $modelKeys = [];
            }

            /** @var array{columns: array<int, string>}|null $primary */
            $primary = Arr::first($schema->getIndexes($table), fn (array $index) => $index['primary']);

            // The key of the model may be only one column of a composite primary key.
            return array_values(array_unique([...$modelKeys, ...$primary['columns'] ?? []]));
        } catch (Throwable) {
            return $modelKeys;
        }
    }

    public function hasColumn(string $column): bool
    {
        try {
            $schema = $this->schema();
            $table = $schema ? $this->find($schema) : null;

            return $schema && $table !== null && $schema->hasColumn($table, $column);
        } catch (Throwable) {
            return false;
        }
    }

    protected function schema(): ?Builder
    {
        return $this->connection instanceof Connection ? $this->connection->getSchemaBuilder() : null;
    }

    /**
     * Find the table in the current schema, or else in the other schemas used by the database for unqualified names.
     */
    protected function find(Builder $schema): ?string
    {
        $tables = [$this->name];
        if (! str_contains($this->name, '.')) {
            $fallback = $this->connection instanceof SqlServerConnection ? ['dbo'] : [];
            foreach ($schema->getCurrentSchemaListing() ?? $fallback as $name) {
                $tables[] = $name.'.'.$this->name;
            }
        }

        return Arr::first($tables, fn (string $name) => $schema->getColumnListing($name) !== []);
    }
}
