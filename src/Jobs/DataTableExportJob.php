<?php

declare(strict_types=1);

namespace Yajra\DataTables\Jobs;

use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Auth\SessionGuard;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as BaseQueryBuilder;
use Illuminate\Database\Query\Expression as RawExpression;
use Illuminate\Database\Query\Grammars\SqlServerGrammar;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\File;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use LogicException;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Common\Exception\IOException;
use OpenSpout\Common\Exception\UnsupportedTypeException;
use OpenSpout\Writer\CSV\Writer as CSVWriter;
use OpenSpout\Writer\Exception\InvalidSheetNameException;
use OpenSpout\Writer\Exception\WriterNotOpenedException;
use OpenSpout\Writer\ODS\Writer as ODSWriter;
use OpenSpout\Writer\WriterInterface;
use OpenSpout\Writer\XLSX\Helper\DateHelper;
use OpenSpout\Writer\XLSX\Writer as XLSXWriter;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use Throwable;
use Yajra\DataTables\Events\ExportCompleted;
use Yajra\DataTables\Events\ExportFailed;
use Yajra\DataTables\Events\ExportStarted;
use Yajra\DataTables\Html\Column;
use Yajra\DataTables\QueryDataTable;
use Yajra\DataTables\Services\DataTable;
use Yajra\DataTables\Support\OpenSpoutExportStyle;
use Yajra\DataTables\Support\QueuedExportProgress;

class DataTableExportJob implements ShouldBeUnique, ShouldQueue
{
    use Batchable;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * @var class-string<DataTable>
     */
    public string $dataTable;

    public array $attributes = [];

    /**
     * @var array<string, Style>
     */
    public array $formatStyles = [];

    /**
     * @param  array{class-string<DataTable>, array}  $instance
     */
    public function __construct(
        array $instance,
        public array $request,
        public int|string|null $user,
        public string $sheetName = 'Sheet1',
        public string $downloadFilename = '',
    ) {
        $this->dataTable = $instance[0];
        $this->attributes = $instance[1];
    }

    /**
     * Execute the job.
     *
     * @throws IOException
     * @throws UnsupportedTypeException
     * @throws WriterNotOpenedException
     * @throws InvalidSheetNameException
     */
    public function handle(): void
    {
        $previousUser = Auth::hasUser() ? Auth::user() : null;

        // A queue worker runs jobs of many users, never keep the user of a previous job.
        // The guard also reads the user from the session and the remember me cookie, hide both during the export.
        /** @var Guard $guard */
        $guard = Auth::guard();
        $sessionUser = null;
        $recaller = null;
        if ($guard instanceof SessionGuard) {
            $sessionUser = $guard->getSession()->pull($guard->getName());
            $recaller = $guard->getRequest()->cookies->get($guard->getRecallerName());
            $guard->getRequest()->cookies->remove($guard->getRecallerName());
        }

        $this->forgetUser();

        try {
            if ($this->user !== null) {
                Auth::onceUsingId($this->user);
            }

            $this->export();
        } finally {
            $this->forgetUser();

            if ($guard instanceof SessionGuard && $sessionUser !== null) {
                $guard->getSession()->put($guard->getName(), $sessionUser);
            }

            if ($guard instanceof SessionGuard && $recaller !== null) {
                $guard->getRequest()->cookies->set($guard->getRecallerName(), $recaller);
            }

            if ($previousUser !== null) {
                Auth::setUser($previousUser);
            }
        }
    }

    protected function forgetUser(): void
    {
        $guard = Auth::guard();

        if (method_exists($guard, 'forgetUser')) {
            $guard->forgetUser();
        } else {
            Auth::forgetGuards();
        }
    }

    /**
     * Export the data as the current user.
     *
     * @throws IOException
     * @throws UnsupportedTypeException
     * @throws WriterNotOpenedException
     * @throws InvalidSheetNameException
     */
    protected function export(): void
    {
        /** @var DataTable $oTable */
        $oTable = resolve($this->dataTable);
        request()->replace($this->request);

        $type = $this->getExportType();
        $storedFilename = $this->getBatchId().'.'.$type;
        $downloadFilename = $this->downloadFilename ?: $storedFilename;

        Event::dispatch(new ExportStarted(
            $this->getBatchId(),
            $this->dataTable,
            $this->user,
            $type,
            $this->getDownloadDisk(),
            $storedFilename,
            $downloadFilename,
        ));

        $tableWithAttributes = $oTable->with($this->attributes);
        $queryCallable = [$tableWithAttributes, 'query'];
        if (! is_callable($queryCallable)) {
            throw new LogicException('DataTable::query must be callable.');
        }
        $query = app()->call($queryCallable);

        $dataTableCallable = [$oTable, 'dataTable'];
        if (! is_callable($dataTableCallable)) {
            throw new LogicException('DataTable::dataTable must be callable.');
        }
        /** @var QueryDataTable $dataTable */
        $dataTable = app()->call($dataTableCallable, compact('query'));
        $dataTable->skipPaging();

        $filename = $storedFilename;

        $path = Storage::disk($this->getDisk())->path($filename);

        $writer = $this->createWriterForExtension(strtolower(pathinfo($filename, PATHINFO_EXTENSION)));
        $writer->openToFile($path);

        if ($writer instanceof XLSXWriter) {
            $sheet = $writer->getCurrentSheet();

            $sheet->setName(substr($this->sheetName, 0, 31));
        }

        $columns = $this->getExportableColumns($oTable);
        $headers = [];

        $columns->each(function (Column $column) use (&$headers) {
            $headers[] = strip_tags($column->title);
        });

        $writer->addRow(Row::fromValues($headers));

        $filteredQuery = $dataTable->getFilteredQuery();
        $totalRows = $dataTable->filteredCount();

        if ($this->usesLazyMethod()) {
            $chunkSize = 1_000;
            if (is_int(config('datatables-export.chunk'))) {
                $chunkSize = config('datatables-export.chunk');
            }
            $query = $this->orderByUniqueColumn($filteredQuery, $this->getUniqueColumn($oTable))->lazy($chunkSize);
        } else {
            $query = $filteredQuery->cursor();
        }

        $processedRows = 0;
        $reportedProgress = 0;

        foreach ($query as $row) {
            $cells = [];

            $defaultDateFormat = 'yyyy-mm-dd';
            if (config('datatables-export.default_date_format')
                && is_string(config('datatables-export.default_date_format'))
            ) {
                $defaultDateFormat = config('datatables-export.default_date_format');
            }

            $columns->map(function (Column $column) use ($row, &$cells, $defaultDateFormat) {
                $property = $column->data;

                /* Handles orthogonal data */
                if (is_array($property)) {
                    $property = $property['_'] ?? $column->name;
                }

                /** @var array|bool|int|string|null|DateTimeInterface $value */
                $value = $this->getValue($row, $property);

                if (isset($column->exportRender)) {
                    $callback = $column->exportRender;
                    $value = $callback($row, $value);
                }

                if (is_array($value)) {
                    $value = json_encode($value);
                }

                switch (true) {
                    case $this->wantsText($column):
                        if ($value instanceof DateTimeInterface) {
                            $cellValue = $value->format($defaultDateFormat);
                        } else {
                            $cellValue = strval($value);
                        }
                        $format = $column->exportFormat ?? '@';
                        break;
                    case $this->wantsDateFormat($column):
                        if ($value instanceof DateTimeInterface) {
                            $cellValue = DateHelper::toExcel($value);
                        } else {
                            $cellValue = $value ? DateHelper::toExcel(Carbon::parse(strval($value))) : '';
                        }
                        $format = $column->exportFormat ?? $defaultDateFormat;
                        break;
                    case $this->wantsNumeric($column):
                        if ($value instanceof DateTimeInterface) {
                            $cellValue = 0.0;
                        } else {
                            $cellValue = floatval($value);
                        }
                        $format = $column->exportFormat;
                        break;
                    case $value instanceof DateTimeInterface:
                        $cellValue = $value;
                        $format = $column->exportFormat ?? $defaultDateFormat;
                        break;
                    default:
                        $cellValue = $this->isNumeric($value) ? floatval($value) : $value;
                        $format = $column->exportFormat ?? NumberFormat::FORMAT_GENERAL;
                }

                $cells[] = Cell::fromValue($cellValue, $this->styleForExportFormat($format));
            });

            $writer->addRow(new Row($cells));

            $processedRows++;
            if ($totalRows > 0) {
                $progress = min(99, (int) floor(($processedRows / $totalRows) * 100));
                if ($progress > $reportedProgress) {
                    $reportedProgress = QueuedExportProgress::report($this->getBatchId(), $processedRows, $totalRows);
                }
            }
        }

        $writer->close();

        if ($this->getS3Disk()) {
            Storage::disk($this->getS3Disk())->putFileAs('', (new File($path)), $filename);
        }

        $emailTo = request('emailTo', request('email_to'));
        if ($emailTo && is_string($emailTo)) {
            $data = ['email' => urldecode($emailTo), 'path' => $path];
            $this->sendResults($data);
        }

        Event::dispatch(new ExportCompleted(
            $this->getBatchId(),
            $this->dataTable,
            $this->user,
            $type,
            $this->getDownloadDisk(),
            $storedFilename,
            $downloadFilename,
        ));
    }

    public function failed(?Throwable $exception): void
    {
        $type = $this->getExportType();
        $storedFilename = $this->getBatchId().'.'.$type;

        Event::dispatch(new ExportFailed(
            $this->getBatchId(),
            $this->dataTable,
            $this->user,
            $type,
            $this->getDownloadDisk(),
            $storedFilename,
            $this->downloadFilename ?: $storedFilename,
            $exception,
        ));
    }

    /**
     * @throws UnsupportedTypeException
     */
    protected function createWriterForExtension(string $extension): WriterInterface
    {
        return match ($extension) {
            'csv' => new CSVWriter,
            'xlsx' => new XLSXWriter,
            'ods' => new ODSWriter,
            default => throw new UnsupportedTypeException('No writers supporting the given type: '.$extension),
        };
    }

    protected function styleForExportFormat(mixed $format): ?Style
    {
        if (! is_string($format) || $format === '') {
            return null;
        }

        return $this->formatStyles[$format] ??= OpenSpoutExportStyle::forFormat($format);
    }

    protected function getDisk(): string
    {
        $disk = 'local';
        if (is_string(config('datatables-export.disk'))) {
            $disk = config('datatables-export.disk');
        }

        return $disk;
    }

    /**
     * @return Collection<array-key, Column>
     */
    protected function getExportableColumns(DataTable $dataTable): Collection
    {
        $columns = $dataTable->html()->getColumns();

        return $columns->filter(fn (Column $column) => $column->exportable);
    }

    protected function getValue(array|Model|\stdClass $row, string $property): mixed
    {
        $segments = preg_split('/\[(.*?)\]\.?/', $property, 2, PREG_SPLIT_DELIM_CAPTURE);
        if ($segments === false) {
            $segments = [];
        }
        [$currentProperty, $glue, $childProperty] = array_pad($segments, 3, null);

        if ($glue === '') {
            $glue = ', ';
        }

        /** @var string $currentProperty */
        $value = data_get($row, $currentProperty.($childProperty ? '.*' : ''));

        if ($childProperty) {
            $value = Arr::map($value, fn ($v) => $this->getValue($v, $childProperty));
        }

        return isset($glue) ? Arr::join($value, $glue) : $value;
    }

    /**
     * Get the unique column defined by the DataTable class.
     */
    protected function getUniqueColumn(DataTable $dataTable): ?string
    {
        if (! method_exists($dataTable, 'exportUniqueColumn')) {
            return null;
        }

        $column = $dataTable->exportUniqueColumn();

        return is_string($column) && $column !== '' ? $column : null;
    }

    /**
     * Add a unique column as the last order of the query.
     *
     * The lazy method runs one query per chunk. When rows have equal order values, the database may return them
     * in a different order for each chunk, and the export would then have duplicate and missing rows.
     */
    protected function orderByUniqueColumn(QueryBuilder $query, ?string $column = null): QueryBuilder
    {
        $model = null;
        $baseQuery = $query;

        if ($query instanceof EloquentBuilder) {
            // Apply the scopes now, so that their joins, groups and orders are known and stay before the unique column.
            $query = $query->applyScopes()->withoutGlobalScopes();
            $baseQuery = $query->getQuery();
            $model = $query->getModel();
        }

        if (! $baseQuery instanceof BaseQueryBuilder) {
            return $query;
        }

        foreach ($column === null ? $this->getKeyColumns($baseQuery, $model) : [$column] as $name) {
            if (! $this->isOrderedBy($baseQuery, $name)) {
                $query->orderBy($name);
            }
        }

        return $query;
    }

    /**
     * Get the qualified key columns of the queried table, or none when the query cannot be ordered by them.
     *
     * @return array<int, string>
     */
    protected function getKeyColumns(BaseQueryBuilder $query, ?Model $model = null): array
    {
        // Databases reject an order by a column that is not part of the distinct, grouped or combined rows.
        if ($this->isDistinct($query)
            || $this->isAggregate($query)
            || $query->groups
            || $query->unions
            || ! is_string($query->from)
        ) {
            return [];
        }

        $segments = preg_split('/\s+as\s+/i', $query->from) ?: [];
        $table = $segments[0];
        $keys = $this->getTableKeys($query, $table, $model?->getTable() === $table ? $model->getKeyName() : null);

        // Laravel adds the table prefix to the first segment, which is the schema for a schema-qualified column.
        $qualifier = $segments[1] ?? ($query->getGrammar()->getTablePrefix() ? Str::afterLast($table, '.') : $table);

        return array_map(fn (string $key) => $qualifier.'.'.$key, $keys);
    }

    /**
     * Get the key of the model if the table has it, or else the primary key of the table.
     *
     * @return array<int, string>
     */
    protected function getTableKeys(BaseQueryBuilder $query, string $table, mixed $modelKey): array
    {
        $modelKeys = is_string($modelKey) && $modelKey !== '' ? [$modelKey] : [];
        $connection = $query->getConnection();
        if (! $connection instanceof Connection) {
            return $modelKeys;
        }

        try {
            $schema = $connection->getSchemaBuilder();
            $table = $this->findTable($schema, $table);
            if ($table === null) {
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

    /**
     * Find the table in the current schema, or else in the other schemas of the PostgreSQL search path.
     */
    protected function findTable(SchemaBuilder $schema, string $table): ?string
    {
        $tables = [$table];
        if (! str_contains($table, '.')) {
            foreach ($schema->getCurrentSchemaListing() ?? [] as $name) {
                $tables[] = $name.'.'.$table;
            }
        }

        return Arr::first($tables, fn (string $name) => $schema->getColumnListing($name) !== []);
    }

    /**
     * Check if the query selects an aggregate of all rows, such as a raw count.
     */
    protected function isAggregate(BaseQueryBuilder $query): bool
    {
        $functions = 'count|count_big|sum|min|max|avg|string_agg|group_concat|array_agg|jsonb?_agg|jsonb?_object_agg'
            .'|json_arrayagg|json_objectagg|bool_and|bool_or|every|bit_and|bit_or|std|stddev\w*|stdevp?|variance|var_\w+|varp?';
        $arguments = '(\((?:[^()]++|(?-1))*+\))';
        $aggregate = '/\b(?:'.$functions.')\s*'.$arguments.'(?!\s*(?:filter\s*'.$arguments.'\s*)?over\b)/i';
        $subquery = '/\((?=\s*select\b)(?:[^()]++|'.$arguments.')*+\)/i';

        foreach ($this->splitColumns($query, $query->columns ?? []) as $column) {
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
    protected function isDistinct(BaseQueryBuilder $query): bool
    {
        if ($query->distinct) {
            return true;
        }

        $column = Arr::first($query->columns ?? []);
        if ($column instanceof Expression) {
            $column = $column->getValue($query->getGrammar());
        }

        return is_string($column) && preg_match('/^\s*distinct\b/i', $column) === 1;
    }

    /**
     * Check if the query is already ordered by the column, SQL Server rejects a repeated order column.
     */
    protected function isOrderedBy(BaseQueryBuilder $query, string $column): bool
    {
        $grammar = $query->getGrammar();
        $name = $this->normalizeOrder($grammar->wrap($column));
        $shortName = $this->normalizeOrder($grammar->wrap(Str::afterLast($column, '.')));
        $names = [$name, $shortName];
        // With joins the unqualified name may be another column, but SQL Server fails when it is the same one.
        $matchesShortName = ! $query->joins || $grammar instanceof SqlServerGrammar;

        foreach ($this->splitColumns($query, $query->columns ?? []) as $selected) {
            $segments = preg_split('/\s+as\s+/i', $selected) ?: [];
            $output = $segments[1] ?? Str::afterLast($selected, '.');

            if (in_array($segments[0], $names, true)) {
                $names[] = $output;
            } elseif ($output === $shortName) {
                // The unqualified name is the output name of another column.
                $matchesShortName = false;
            }
        }

        if (! $matchesShortName || $this->isSelectedFromOtherTable($query, $column)) {
            $names = array_diff($names, $name === $shortName ? [] : [$shortName]);
        }

        /** @var array<array-key, array{column?: mixed, sql?: mixed}> $orders */
        $orders = ($query->unions ? $query->unionOrders : $query->orders) ?? [];
        $columns = array_map(
            fn (array $order) => isset($order['sql']) ? new RawExpression($order['sql']) : $order['column'] ?? null,
            $orders,
        );

        return array_intersect($this->splitColumns($query, $columns), $names) !== [];
    }

    /**
     * Check if the unqualified name of the column is only selected by the wildcard of another table.
     */
    protected function isSelectedFromOtherTable(BaseQueryBuilder $query, string $column): bool
    {
        $grammar = $query->getGrammar();
        $name = Str::afterLast($column, '.');
        $wildcards = array_filter(
            $this->splitColumns($query, $query->columns ?? []),
            fn (string $selected) => $selected === '*' || str_ends_with($selected, '.*'),
        );
        $keyWildcard = $this->normalizeOrder($grammar->wrap(Str::beforeLast($column, '.').'.*'));

        if (! $query->joins || $wildcards === [] || array_intersect(['*', $keyWildcard], $wildcards) !== []) {
            return false;
        }

        $connection = $query->getConnection();
        foreach ([$query->from, ...array_column($query->joins, 'table')] as $source) {
            if (! is_string($source) || ! $connection instanceof Connection) {
                continue;
            }

            $segments = preg_split('/\s+as\s+/i', $source) ?: [];
            $wildcard = $this->normalizeOrder($grammar->wrap(($segments[1] ?? $source).'.*'));

            try {
                if (in_array($wildcard, $wildcards, true)
                    && $connection->getSchemaBuilder()->hasColumn($segments[0], $name)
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
     * Get the normalized SQL of each column, raw SQL may have many columns.
     *
     * @param  array<array-key, mixed>  $columns
     * @return array<int, string>
     */
    protected function splitColumns(BaseQueryBuilder $query, array $columns): array
    {
        $grammar = $query->getGrammar();
        $names = [];

        foreach ($columns as $column) {
            if ($column instanceof Expression) {
                $sql = (string) $column->getValue($grammar);
            } elseif (is_string($column)) {
                $sql = $grammar->wrap($column);
            } else {
                continue;
            }

            // Split on commas, except the commas between parentheses.
            $parts = preg_split('/(\((?:[^()]++|(?1))*+\))(*SKIP)(*FAIL)|,/', $sql) ?: [];
            array_push($names, ...array_map($this->normalizeOrder(...), $parts));
        }

        return $names;
    }

    /**
     * Remove the direction, the identifier quotes and the schema of an order column.
     */
    protected function normalizeOrder(string $sql): string
    {
        $sql = (string) preg_replace('/\s+(asc|desc)(\s+nulls\s+(first|last))?\s*$/i', '', $sql);

        $sql = trim(str_replace(['"', '`', '[', ']'], '', $sql));

        return Str::lower((string) preg_replace('/^(?:[^.\s()+*\/-]+\.)+([^.]+\.[^.]+)$/', '$1', $sql));
    }

    protected function usesLazyMethod(): bool
    {
        return config('datatables-export.method', 'lazy') === 'lazy';
    }

    protected function wantsText(Column $column): bool
    {
        if (! isset($column['exportFormat'])) {
            return false;
        }

        return in_array($column['exportFormat'], (array) config('datatables-export.text_formats', ['@']));
    }

    protected function wantsDateFormat(Column $column): bool
    {
        if (! isset($column['exportFormat'])) {
            return false;
        }

        /** @var array $formats */
        $formats = config('datatables-export.date_formats', []);

        return in_array($column['exportFormat'], $formats);
    }

    protected function wantsNumeric(Column $column): bool
    {
        return Str::contains($column->exportFormat, ['0', '#']);
    }

    /**
     * @param  int|bool|string|null  $value
     */
    protected function isNumeric($value): bool
    {
        // Skip numeric style if value has leading zeroes.
        if (Str::startsWith(strval($value), '0')) {
            return false;
        }

        return is_numeric($value);
    }

    protected function getS3Disk(): string
    {
        $disk = '';
        if (config('datatables-export.s3_disk') && is_string(config('datatables-export.s3_disk'))) {
            $disk = config('datatables-export.s3_disk');
        }

        return $disk;
    }

    protected function getDownloadDisk(): string
    {
        return $this->getS3Disk() ?: $this->getDisk();
    }

    protected function getExportType(): string
    {
        $exportType = $this->request['export_type'] ?? $this->request['exportType'] ?? 'xlsx';

        return is_string($exportType) && Str::startsWith(Str::lower($exportType), 'csv') ? 'csv' : 'xlsx';
    }

    protected function getBatchId(): string
    {
        return is_string($this->batchId) ? $this->batchId : '';
    }

    public function sendResults(array $data): void
    {
        Mail::send('datatables-export::export-email', $data, function ($message) use ($data) {
            $message->attach($data['path']);
            $message->to($data['email'])
                ->subject('Export Report');
            $message->from(config('datatables-export.mail_from'));
        });
    }
}
