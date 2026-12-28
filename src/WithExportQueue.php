<?php

namespace Yajra\DataTables;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Yajra\DataTables\Jobs\DataTableExportJob;

/**
 * @mixin \Yajra\DataTables\Services\DataTable
 */
trait WithExportQueue
{
    /**
     * Process dataTables needed render output.
     *
     * @param  string|null  $view
     * @param  array  $data
     * @param  array  $mergeData
     * @return mixed
     *
     * @throws \Throwable
     */
    public function render(string $view = null, array $data = [], array $mergeData = [])
    {
        if (request()->ajax() && request('action') == 'exportQueue') {
            return $this->exportQueue();
        }

        return parent::render($view, $data, $mergeData);
    }

    /**
     * Create and run batch job.
     *
     * @return string
     *
     * @throws \Throwable
     */
    public function exportQueue(): string
    {
        $user = Auth::id();
        $job = new DataTableExportJob(
            [self::class, $this->attributes],
            request()->all(),
            $user ?? 0,
            $this->sheetName(),
        );

        $pendingBatch = Bus::batch([$job])->name('datatables-export');
        $pendingBatch->options[DataTableExportJob::USER_OPTION] = $user === null ? null : (string) $user;
        $batch = $pendingBatch->dispatch();

        return $batch->id;
    }

    /**
     * Default sheet name.
     * Character limit 31.
     *
     * @return string
     */
    protected function sheetName(): string
    {
        return request('sheetName', 'Sheet1');
    }
}
