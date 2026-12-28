<?php

declare(strict_types=1);

namespace Yajra\DataTables\Support;

use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as BaseQueryBuilder;
use Illuminate\Database\Query\Expression as RawExpression;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Database\Query\Grammars\SqlServerGrammar;
use Illuminate\Support\Arr;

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
            // Apply the scopes now, so that their joins, groups and orders are known and stay first.
            $query = $query->applyScopes()->withoutGlobalScopes();
            $baseQuery = $query->getQuery();
            $model = $query->getModel();
        }

        // The MongoDB package extends the query builder, but does not use SQL.
        if ($baseQuery instanceof BaseQueryBuilder && ! self::isMongoDb($baseQuery)) {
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

    protected static function isMongoDb(BaseQueryBuilder $query): bool
    {
        $connection = $query->getConnection();

        return $connection instanceof Connection && $connection->getDriverName() === 'mongodb';
    }

    /**
     * Get the columns that identify a row, or none when the query cannot be ordered by them.
     *
     * @return array<int, string>
     */
    protected function keyColumns(): array
    {
        $columns = $this->selectedColumns();
        if ($this->query->distinct || $this->query->unions || ($columns !== [] && $columns[0]->isDistinct())) {
            return [];
        }

        if ($this->query->groups) {
            return $this->groupColumns($this->query->groups);
        }

        // An aggregate without groups combines all rows into one.
        $isAggregate = array_filter($columns, fn (SqlColumn $column) => $column->isAggregate()) !== [];
        if ($isAggregate || ! is_string($this->query->from)) {
            return [];
        }

        $table = new QueryTable($this->query->getConnection(), $this->query->from);
        $modelKey = $this->model?->getTable() === $table->name ? $this->model->getKeyName() : null;

        return array_map($table->qualify(...), $table->keys($modelKey));
    }

    /**
     * Get the grouped columns, or none for raw SQL since it may have modifiers that are not valid in an order.
     *
     * @param  array<array-key, mixed>  $groups
     * @return array<int, string>
     */
    protected function groupColumns(array $groups): array
    {
        $columns = [];

        foreach ($groups as $group) {
            if (! is_string($group)) {
                return [];
            }

            $columns[] = $this->isShadowed($group) ? $this->qualify($group) : $group;
        }

        return $columns;
    }

    /**
     * Check if an order by the grouped column would use another selected column with the same output name.
     */
    protected function isShadowed(string $group): bool
    {
        $column = $this->column($group);

        return $column->table() === '' && array_filter(
            $this->selectedColumns(),
            fn (SqlColumn $selected) => $selected->outputName() === $column->name()
                && $selected->name() !== $column->name(),
        ) !== [];
    }

    /**
     * Add the table that has the column, a grouped alias is not a column of a table and stays the same.
     */
    protected function qualify(string $column): string
    {
        $table = $this->column($column)->table() === ''
            ? Arr::first($this->tables(), fn (QueryTable $table) => $table->hasColumn($column))
            : null;

        return $table ? $table->qualify($column) : $column;
    }

    /**
     * Check if the query is already ordered by the column, SQL Server rejects a repeated order column.
     */
    protected function isOrderedBy(string $name): bool
    {
        $sql = $this->column($name)->sql;
        $column = $this->resolveColumn($name);
        $orderableNames = $this->orderableNames($column);

        foreach ($this->orderedColumns() as $ordered) {
            if ($ordered->sql === $sql
                || in_array($ordered->source, $orderableNames, true)
                || $this->isSameColumn($ordered, $column)
            ) {
                return true;
            }

            // The position of a column after a wildcard is not known, so it may be the same column.
            if ($this->grammar instanceof SqlServerGrammar && ctype_digit($ordered->sql)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get the column of a table for an unqualified name or an alias.
     */
    protected function resolveColumn(string $name): SqlColumn
    {
        $column = $this->column($this->qualify($name));
        if ($column->table() !== '') {
            return $column;
        }

        $selected = Arr::first($this->selectedColumns(), fn (SqlColumn $selected) => $selected->alias === $column->sql);
        if ($selected) {
            return $selected;
        }

        return $this->query->joins || $this->tables() === []
            ? $column
            : $this->column($this->tables()[0]->qualify($name));
    }

    /**
     * Get the unqualified names that refer to the column when they are used in an order.
     *
     * @return array<int, string>
     */
    protected function orderableNames(SqlColumn $column): array
    {
        $aliases = [];
        $isTakenByOtherColumn = false;

        foreach ($this->selectedColumns() as $selected) {
            if ($selected->source === $column->name() || $this->isSameColumn($selected, $column)) {
                $aliases[] = $selected->outputName();
            } elseif ($selected->outputName() === $column->name()) {
                $isTakenByOtherColumn = true;
            }
        }

        $aliases = array_values(array_diff($aliases, [$column->name()]));

        // With joins the unqualified name may be another column, but SQL Server fails when it is the same one.
        $isAmbiguous = $this->query->joins && ! $this->grammar instanceof SqlServerGrammar;
        if ($isTakenByOtherColumn || $isAmbiguous || $this->isSelectedByOtherWildcard($column)) {
            return $aliases;
        }

        return [...$aliases, $column->name()];
    }

    /**
     * Check if the name of the column is only selected by the wildcard of another table.
     */
    protected function isSelectedByOtherWildcard(SqlColumn $column): bool
    {
        $wildcards = array_filter($this->selectedColumns(), fn (SqlColumn $selected) => $selected->isWildcard());
        if (! $this->query->joins || $wildcards === []) {
            return false;
        }

        foreach ($wildcards as $wildcard) {
            if ($wildcard->table() === '' || $this->isSameTable($wildcard, $column)) {
                return false;
            }
        }

        foreach ($this->tables() as $table) {
            $tableColumn = $this->column($table->qualify('*'));
            $isSelected = array_filter(
                $wildcards,
                fn (SqlColumn $wildcard) => $this->isSameTable($wildcard, $tableColumn),
            ) !== [];

            if ($isSelected && $table->hasColumn($column->name())) {
                return true;
            }
        }

        return false;
    }

    protected function isSameColumn(SqlColumn $first, SqlColumn $second): bool
    {
        return $first->name() === $second->name() && $this->isSameTable($first, $second);
    }

    protected function isSameTable(SqlColumn $first, SqlColumn $second): bool
    {
        return $this->resolveTable($first->table()) === $this->resolveTable($second->table());
    }

    /**
     * Get the name of the table in the query, the name used by a column may have or leave out the schema.
     */
    protected function resolveTable(string $name): string
    {
        $tables = array_map(
            fn (QueryTable $table) => $this->column($table->qualify('*'))->table(),
            $this->tables(),
        );

        if ($name === '' || in_array($name, $tables, true) || preg_match('/[\s()+*\/-]/', $name) === 1) {
            return $name;
        }

        return Arr::first(
            $tables,
            fn (string $table) => str_ends_with($table, '.'.$name) || str_ends_with($name, '.'.$table),
            $name,
        );
    }

    /**
     * Get the tables of the query, without subqueries and raw SQL.
     *
     * @return array<int, QueryTable>
     */
    protected function tables(): array
    {
        $tables = [$this->query->from, ...array_column($this->query->joins ?? [], 'table')];

        return array_map(
            fn (string $table) => new QueryTable($this->query->getConnection(), $table),
            array_values(array_filter($tables, is_string(...))),
        );
    }

    /**
     * @return array<int, SqlColumn>
     */
    protected function selectedColumns(): array
    {
        return SqlColumn::parse($this->grammar, $this->query->columns ?? []);
    }

    /**
     * Get the ordered columns without their direction, an order by a list of values is not an order by the column.
     *
     * @return array<int, SqlColumn>
     */
    protected function orderedColumns(): array
    {
        /** @var array<array-key, array{column?: mixed, sql?: mixed, type?: string}> $orders */
        $orders = ($this->query->unions ? $this->query->unionOrders : $this->query->orders) ?? [];
        $columns = array_map(
            fn (array $order) => isset($order['sql']) ? new RawExpression($order['sql']) : $order['column'] ?? null,
            array_filter($orders, fn (array $order) => ($order['type'] ?? null) !== 'InOrderOf'),
        );

        return array_map(
            function (SqlColumn $ordered) {
                $column = $ordered->withoutDirection();

                return $this->selectedColumnAt($column->sql) ?? $column;
            },
            SqlColumn::parse($this->grammar, $columns),
        );
    }

    /**
     * Get the selected column of an order by its position, such as "order by 1".
     */
    protected function selectedColumnAt(string $position): ?SqlColumn
    {
        if (! ctype_digit($position)) {
            return null;
        }

        $columns = array_slice($this->selectedColumns(), 0, (int) $position);
        $hasWildcard = array_filter($columns, fn (SqlColumn $column) => $column->isWildcard()) !== [];

        return $hasWildcard || count($columns) !== (int) $position ? null : Arr::last($columns);
    }

    protected function column(string $name): SqlColumn
    {
        return new SqlColumn($this->grammar->wrap($name));
    }
}
