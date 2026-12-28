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
use Illuminate\Support\Collection;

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
        if (! $baseQuery instanceof BaseQueryBuilder || self::isMongoDb($baseQuery)) {
            return $query;
        }

        $order = new self($baseQuery, $model);
        $columns = $order->keyColumns();
        if ($column !== null) {
            // The given column may be null or repeated, for example with a left join, so the key is still needed.
            array_unshift($columns, $column);
        }

        foreach ($columns as $name) {
            if (! $order->isOrderedBy($name)) {
                $baseQuery->orderBy($name);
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
        if ($this->query->distinct || $this->query->unions || $columns->first()?->isDistinct()) {
            return [];
        }

        if ($this->query->groups) {
            return $this->groupColumns($this->query->groups);
        }

        // An aggregate without groups combines all rows into one.
        $isAggregate = $columns->contains(fn (SqlColumn $column) => $column->isAggregate());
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

        return $column->table() === '' && $this->selectedColumns()->contains(
            fn (SqlColumn $selected) => $selected->outputName() === $column->name()
                && $selected->name() !== $column->name(),
        );
    }

    /**
     * Add the table that has the column, a grouped alias is not a column of a table and stays the same.
     */
    protected function qualify(string $column): string
    {
        if ($this->column($column)->table() !== '') {
            return $column;
        }

        $table = $this->tables()->first(fn (QueryTable $table) => $table->hasColumn($column));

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

        // The position of a column after a wildcard is not known, so on SQL Server it may be the same column.
        $isSqlServer = $this->grammar instanceof SqlServerGrammar;

        return $this->orderedColumns()->contains(
            fn (SqlColumn $ordered) => $ordered->sql === $sql
                || in_array($ordered->source, $orderableNames, true)
                || $this->isSameColumn($ordered, $column)
                || ($isSqlServer && ctype_digit($ordered->sql)),
        );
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

        $selected = $this->selectedColumns()->first(fn (SqlColumn $selected) => $selected->alias === $column->sql);
        if ($selected) {
            return $selected;
        }

        $table = $this->query->joins ? null : $this->tables()->first();

        return $table ? $this->column($table->qualify($name)) : $column;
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
        if (! $this->query->joins) {
            return false;
        }

        $wildcards = $this->selectedColumns()->filter(fn (SqlColumn $selected) => $selected->isWildcard());
        $isSelected = $wildcards->contains(
            fn (SqlColumn $wildcard) => $wildcard->table() === '' || $this->isSameTable($wildcard, $column),
        );

        return ! $isSelected && $this->tables()->contains(
            fn (QueryTable $table) => $wildcards->contains(
                fn (SqlColumn $wildcard) => $this->isSameTable($wildcard, $this->wildcard($table)),
            ) && $table->hasColumn($column->name()),
        );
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
        $tables = $this->tables()->map(fn (QueryTable $table) => $this->wildcard($table)->table());

        if ($name === '' || $tables->containsStrict($name) || preg_match('/[\s()+*\/-]/', $name) === 1) {
            return $name;
        }

        return $tables->first(
            fn (string $table) => str_ends_with($table, '.'.$name) || str_ends_with($name, '.'.$table),
            $name,
        );
    }

    /**
     * Get the tables of the query, without subqueries and raw SQL.
     *
     * @return Collection<int, QueryTable>
     */
    protected function tables(): Collection
    {
        return collect([$this->query->from, ...array_column($this->query->joins ?? [], 'table')])
            ->filter(fn (mixed $table) => is_string($table))
            ->map(fn (string $table) => new QueryTable($this->query->getConnection(), $table))
            ->values();
    }

    /**
     * @return Collection<int, SqlColumn>
     */
    protected function selectedColumns(): Collection
    {
        return collect(SqlColumn::parse($this->grammar, $this->query->columns ?? []));
    }

    /**
     * Get the ordered columns without their direction, an order by a list of values is not an order by the column.
     *
     * @return Collection<int, SqlColumn>
     */
    protected function orderedColumns(): Collection
    {
        /** @var array<array-key, array{column?: mixed, sql?: mixed, type?: string}> $orders */
        $orders = ($this->query->unions ? $this->query->unionOrders : $this->query->orders) ?? [];
        $columns = array_map(
            fn (array $order) => isset($order['sql']) ? new RawExpression($order['sql']) : $order['column'] ?? null,
            array_filter($orders, fn (array $order) => ($order['type'] ?? null) !== 'InOrderOf'),
        );

        return collect(SqlColumn::parse($this->grammar, $columns))
            ->map(fn (SqlColumn $column) => $column->withoutDirection())
            ->map(fn (SqlColumn $column) => $this->selectedColumnAt($column->sql) ?? $column);
    }

    /**
     * Get the selected column of an order by its position, such as "order by 1".
     */
    protected function selectedColumnAt(string $position): ?SqlColumn
    {
        if (! ctype_digit($position)) {
            return null;
        }

        $columns = $this->selectedColumns()->take((int) $position);
        $hasWildcard = $columns->contains(fn (SqlColumn $column) => $column->isWildcard());

        return $hasWildcard || $columns->count() !== (int) $position ? null : $columns->last();
    }

    protected function column(string $name): SqlColumn
    {
        return new SqlColumn($this->grammar->wrap($name));
    }

    protected function wildcard(QueryTable $table): SqlColumn
    {
        return $this->column($table->qualify('*'));
    }
}
