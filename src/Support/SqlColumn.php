<?php

declare(strict_types=1);

namespace Yajra\DataTables\Support;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Support\Str;

/**
 * A selected or ordered column of a query, as lower case SQL without identifier quotes.
 */
class SqlColumn
{
    protected const TEXT = "'(?:[^']|'')*+'";

    protected const AGGREGATES = 'count|count_big|approx_count_distinct|sum|min|max|avg|any_value|string_agg'
        .'|group_concat|listagg|array_agg|xmlagg|jsonb?_agg|jsonb?_object_agg|json_arrayagg|json_objectagg'
        .'|json_group_array|json_group_object|bool_and|bool_or|every|bit_and|bit_or|bit_xor|checksum_agg|mode|median'
        .'|percentile_cont|percentile_disc|std|stddev\w*|stdevp?|variance|var_\w+|varp?|corr|covar_\w+|regr_\w+';

    public readonly string $sql;

    public readonly string $source;

    public readonly ?string $alias;

    public function __construct(protected string $rawSql)
    {
        [$source, $alias] = $this->splitAlias(trim($rawSql));

        $this->sql = $this->normalize($rawSql);
        $this->source = $this->normalize($source);
        $this->alias = $alias === null ? null : $this->normalize($alias);
    }

    /**
     * Get the columns of a query clause, raw SQL may have many columns.
     *
     * @param  array<array-key, mixed>  $columns
     * @return array<int, self>
     */
    public static function parse(Grammar $grammar, array $columns): array
    {
        $parsed = [];

        foreach ($columns as $column) {
            if (is_string($column)) {
                $parsed[] = new self($grammar->wrap($column));
            } elseif ($column instanceof Expression) {
                // Split on commas, except the commas in texts and between parentheses.
                $pattern = '/(?:'.self::TEXT."|(\((?:[^()']++|".self::TEXT.'|(?1))*+\)))(*SKIP)(*FAIL)|,/';
                $parts = preg_split($pattern, (string) $grammar->getValue($column)) ?: [];
                array_push($parsed, ...array_map(fn (string $part) => new self($part), $parts));
            }
        }

        return $parsed;
    }

    /**
     * Get the name of the column without its table.
     */
    public function name(): string
    {
        return Str::afterLast($this->source, '.');
    }

    /**
     * Get the table of the column, or an empty text for an unqualified column.
     */
    public function table(): string
    {
        return str_contains($this->source, '.') ? Str::beforeLast($this->source, '.') : '';
    }

    /**
     * Get the name of the column in the result of the query.
     */
    public function outputName(): string
    {
        return $this->alias ?? $this->name();
    }

    /**
     * Get the column of an order without its direction.
     */
    public function withoutDirection(): self
    {
        return new self((string) preg_replace('/\s+(asc|desc)(\s+nulls\s+(first|last))?\s*$/i', '', $this->rawSql));
    }

    public function isWildcard(): bool
    {
        return $this->name() === '*';
    }

    public function isDistinct(): bool
    {
        return preg_match('/^distinct\b/', $this->sql) === 1;
    }

    /**
     * Check if the column combines rows of the query, an aggregate of a subquery or a window does not.
     */
    public function isAggregate(): bool
    {
        $arguments = '(\((?:[^()]++|(?-1))*+\))';
        $window = '(?!\s*(?:(?:filter|within\s+group)\s*'.$arguments.'\s*)*+over\b)';

        // Texts may have parentheses and names of functions.
        $sql = (string) preg_replace('/'.self::TEXT.'/', "''", $this->sql);
        $sql = (string) preg_replace('/\((?=\s*select\b)(?:[^()]++|'.$arguments.')*+\)/', '', $sql);
        // With many arguments, the min and max of SQLite compare values of the same row.
        $sql = (string) preg_replace('/\b(?:min|max)\s*(?=\((?:[^(),]++|'.$arguments.')*+,)/', '', $sql);

        return preg_match('/\b(?:'.self::AGGREGATES.')\s*'.$arguments.$window.'/', $sql) === 1;
    }

    /**
     * @return array{string, string|null}
     */
    protected function splitAlias(string $sql): array
    {
        if (preg_match('/^(.*\S)\s+as\s+([^()]+)$/is', $sql, $matches) === 1) {
            return [$matches[1], $matches[2]];
        }

        // Raw SQL may leave out the "as", but the last word is not an alias when it follows an operator.
        $operators = 'distinct|all|not|and|or|xor|is|in|like|ilike|between|div|mod|when|then|else|collate';
        $source = '(.*[\w)\'"`\]])(?<!\b(?:'.$operators.'))';
        $alias = '(?!(?:end|null|true|false)$)([a-z_]\w*|"[^"]+"|`[^`]+`|\[[^\]]+\])';

        return preg_match('/^'.$source.'\s+'.$alias.'$/is', $sql, $matches) === 1
            ? [$matches[1], $matches[2]]
            : [$sql, null];
    }

    protected function normalize(string $sql): string
    {
        return Str::lower(trim(str_replace(['"', '`', '[', ']'], '', $sql)));
    }
}
