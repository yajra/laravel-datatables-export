<?php

declare(strict_types=1);

namespace Yajra\DataTables\Jobs;

use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Auth\SessionGuard;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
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
use Yajra\DataTables\Support\UniqueOrder;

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
            $query = UniqueOrder::apply($filteredQuery, $this->getUniqueColumn($oTable))->lazy($chunkSize);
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
