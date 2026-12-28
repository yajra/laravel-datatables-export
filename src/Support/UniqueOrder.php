<?php

declare(strict_types=1);

namespace Yajra\DataTables\Support;

use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as BaseQueryBuilder;
use Illuminate\Database\Query\Expression as RawExpression;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Database\Query\Grammars\SqlServerGrammar;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Throwable;

/**
 * Adds unique columns as the last order of a query.
 *
 * The lazy method runs one query per chunk. When rows have equal order values, the database may return them
 * in a different order for each chunk, and the export would then have duplicate and missing rows.
 */
class UniqueOrder
{
    protected Grammar $grammar;

    public function __construct(protected BaseQueryBuilder $query, protected ?Model $model = null)
    {
        $this->grammar = $query->getGrammar();
    }

    /**
     * Order the query by the given column, and then by the key of its rows.
     */
    public static function apply(QueryBuilder $query, ?string $column = null): QueryBuilder
    {
        $model = null;
        $baseQuery = $query;

        if ($query instanceof EloquentBuilder) {
            // Apply the scopes now, so that their joins, groups and orders are known and stay before the unique columns.
            $query = $query->applyScopes()->withoutGlobalScopes();
            $baseQuery = $query->getQuery();
            $model = $query->getModel();
        }

        if ($baseQuery instanceof BaseQueryBuilder) {
            $order = new self($baseQuery, $model);

            // The given column may be null or repeated, for example with a left join, so the key is still needed.
            foreach ([...($column === null ? [] : [$column]), ...$order->keyColumns()] as $name) {
                if (! $order->isOrderedBy($name)) {
                    $baseQuery->orderBy($name);
                }
            }
        }

        return $query;
    }

    /**
     * Get the columns that identify a row, or none when the query cannot be ordered by them.
     *
     * @return array<int, string>
     */
    protected function keyColumns(): array
    {
        if ($this->isDistinct() || $this->query->unions) {
            return [];
        }

        if ($this->query->groups) {
            // The grouped columns are unique, but raw SQL may have modifiers that are not valid in an order.
            $groups = array_values(array_filter($this->query->groups, is_string(...)));

            return count($groups) === count($this->query->groups) ? $groups : [];
        }

        if ($this->isAggregate() || ! is_string($this->query->from)) {
            return [];
        }

        [$table, $alias] = $this->parseAlias($this->query->from);
        // Laravel adds the table prefix to the first segment, which is the schema for a schema-qualified column.
        $qualifier = $alias ?? ($this->grammar->getTablePrefix() ? Str::afterLast($table, '.') : $table);

        return array_map(fn (string $key) => $qualifier.'.'.$key, $this->tableKeys($table));
    }

    /**
     * Get the key of the model if the table has it, or else the primary key of the table.
     *
     * @return array<int, string>
     */
    protected function tableKeys(string $table): array
    {
        $modelKey = $this->model?->getTable() === $table ? $this->model->getKeyName() : null;
        $modelKeys = is_string($modelKey) && $modelKey !== '' ? [$modelKey] : [];

        try {
            $schema = $this->schema();
            $table = $schema ? $this->findTable($schema, $table) : null;
            if (! $schema || $table === null) {
                return $modelKeys;
            }

            // A model of a database view may keep the default key name without having the column.
            if ($modelKeys !== [] && $schema->hasColumn($table, $modelKeys[0])) {
                return $modelKeys;
            }

            /** @var array{columns: array<int, string>}|null $primary */
            $primary = Arr::first($schema->getIndexes($table), fn (array $index) => $index['primary']);

            return $primary['columns'] ?? [];
        } catch (Throwable) {
            return $modelKeys;
        }
    }

    protected function schema(): ?SchemaBuilder
    {
        $connection = $this->query->getConnection();

        return $connection instanceof Connection ? $connection->getSchemaBuilder() : null;
    }

    /**
     * Find the table in the current schema, or else in the other schemas used by the database for unqualified names.
     */
    protected function findTable(SchemaBuilder $schema, string $table): ?string
    {
        $tables = [$table];
        if (! str_contains($table, '.')) {
            $fallback = $this->grammar instanceof SqlServerGrammar ? ['dbo'] : [];
            foreach ($schema->getCurrentSchemaListing() ?? $fallback as $name) {
                $tables[] = $name.'.'.$table;
            }
        }

        return Arr::first($tables, fn (string $name) => $schema->getColumnListing($name) !== []);
    }

    /**
     * Check if the query selects an aggregate of all rows, such as a raw count.
     */
    protected function isAggregate(): bool
    {
        $functions = 'count|count_big|approx_count_distinct|sum|min|max|avg|any_value|string_agg|group_concat|listagg'
            .'|array_agg|xmlagg|jsonb?_agg|jsonb?_object_agg|json_arrayagg|json_objectagg|json_group_array|json_group_object'
            .'|bool_and|bool_or|every|bit_and|bit_or|bit_xor|checksum_agg|mode|median|percentile_cont|percentile_disc'
            .'|std|stddev\w*|stdevp?|variance|var_\w+|varp?|corr|covar_\w+|regr_\w+';
        $arguments = '(\((?:[^()]++|(?-1))*+\))';
        $window = '(?!\s*(?:(?:filter|within\s+group)\s*'.$arguments.'\s*)*+over\b)';
        $aggregate = '/\b(?:'.$functions.')\s*'.$arguments.$window.'/i';
        $subquery = '/\((?=\s*select\b)(?:[^()]++|'.$arguments.')*+\)/i';

        foreach ($this->normalizedColumns($this->query->columns ?? []) as $column) {
            // An aggregate of a subquery or a window does not combine the rows of the query.
            if (preg_match($aggregate, (string) preg_replace($subquery, '', $column)) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if the query selects distinct rows, including a distinct written as raw SQL.
     */
    protected function isDistinct(): bool
    {
        $column = $this->normalizedColumns($this->query->columns ?? [])[0] ?? '';

        return $this->query->distinct || preg_match('/^distinct\b/', $column) === 1;
    }

    /**
     * Check if the query is already ordered by the column, SQL Server rejects a repeated order column.
     */
    protected function isOrderedBy(string $column): bool
    {
        $name = $this->normalizeName($column);
        $shortName = $this->normalizeName(Str::afterLast($column, '.'));
        $names = [$name];
        // With joins the unqualified name may be another column, but SQL Server fails when it is the same one.
        $matchesShortName = ! $this->query->joins || $this->grammar instanceof SqlServerGrammar;

        foreach ($this->normalizedColumns($this->query->columns ?? []) as $selected) {
            [$source, $alias] = $this->parseAlias($selected);
            $output = $alias ?? Str::afterLast($source, '.');

            if ($source === $shortName || $this->isSameColumn($source, $name)) {
                $names[] = $output;
            } elseif ($output === $shortName) {
                // The unqualified name is the output name of another column.
                $matchesShortName = false;
            }
        }

        $names = array_diff($names, $name === $shortName ? [] : [$shortName]);
        if ($matchesShortName && ! $this->isSelectedFromOtherTable($column)) {
            $names[] = $shortName;
        }

        /** @var array<array-key, array{column?: mixed, sql?: mixed}> $orders */
        $orders = ($this->query->unions ? $this->query->unionOrders : $this->query->orders) ?? [];
        $columns = array_map(
            fn (array $order) => isset($order['sql']) ? new RawExpression($order['sql']) : $order['column'] ?? null,
            $orders,
        );

        foreach ($this->normalizedColumns($columns) as $ordered) {
            if (in_array($ordered, $names, true) || $this->isSameColumn($ordered, $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if the unqualified name of the column is only selected by the wildcard of another table.
     */
    protected function isSelectedFromOtherTable(string $column): bool
    {
        $wildcards = array_filter(
            $this->normalizedColumns($this->query->columns ?? []),
            fn (string $selected) => $selected === '*' || str_ends_with($selected, '.*'),
        );
        $isSelected = fn (string $wildcard) => array_filter(
            $wildcards,
            fn (string $selected) => $this->isSameColumn($selected, $wildcard),
        ) !== [];

        if (! $this->query->joins
            || in_array('*', $wildcards, true)
            || $isSelected($this->normalizeName(Str::beforeLast($column, '.').'.*'))
        ) {
            return false;
        }

        foreach ([$this->query->from, ...array_column($this->query->joins, 'table')] as $source) {
            if (! is_string($source)) {
                continue;
            }

            [$table, $alias] = $this->parseAlias($source);

            try {
                if ($isSelected($this->normalizeName(($alias ?? $table).'.*'))
                    && $this->schema()?->hasColumn($table, Str::afterLast($column, '.'))
                ) {
                    return true;
                }
            } catch (Throwable) {
                continue;
            }
        }

        return false;
    }

    /**
     * Check if two qualified names are the same column, one of them may also have the schema.
     */
    protected function isSameColumn(string $first, string $second): bool
    {
        if ($first === $second) {
            return true;
        }

        [$short, $long] = strlen($first) < strlen($second) ? [$first, $second] : [$second, $first];

        return str_contains($short, '.')
            && str_ends_with($long, '.'.$short)
            && preg_match('/[\s()+*\/-]/', Str::beforeLast($long, '.'.$short)) === 0;
    }

    /**
     * Get the normalized SQL of each column, raw SQL may have many columns.
     *
     * @param  array<array-key, mixed>  $columns
     * @return array<int, string>
     */
    protected function normalizedColumns(array $columns): array
    {
        $names = [];

        foreach ($columns as $column) {
            if ($column instanceof Expression) {
                $sql = (string) $column->getValue($this->grammar);
            } elseif (is_string($column)) {
                $sql = $this->grammar->wrap($column);
            } else {
                continue;
            }

            // Split on commas, except the commas between parentheses.
            $parts = preg_split('/(\((?:[^()]++|(?1))*+\))(*SKIP)(*FAIL)|,/', $sql) ?: [];
            array_push($names, ...array_map($this->normalizeSql(...), $parts));
        }

        return $names;
    }

    protected function normalizeName(string $column): string
    {
        return $this->normalizeSql($this->grammar->wrap($column));
    }

    /**
     * Remove the identifier quotes and the order direction of a column.
     */
    protected function normalizeSql(string $sql): string
    {
        $sql = (string) preg_replace('/\s+(asc|desc)(\s+nulls\s+(first|last))?\s*$/i', '', $sql);

        return Str::lower(trim(str_replace(['"', '`', '[', ']'], '', $sql)));
    }

    /**
     * Split a table or a selected column into its name and alias.
     *
     * @return array{string, string|null}
     */
    protected function parseAlias(string $sql): array
    {
        return preg_match('/^(.*\S)\s+as\s+([^()]+)$/is', $sql, $matches) === 1
            ? [$matches[1], $matches[2]]
            : [$sql, null];
    }
}
