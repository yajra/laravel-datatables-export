<?php

namespace Yajra\DataTables\Livewire;

use Illuminate\Bus\Batch;
use Illuminate\Contracts\Support\Renderable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Yajra\DataTables\Jobs\DataTableExportJob;

/**
 * @property Batch $exportBatch
 */
class ExportButtonComponent extends Component
{
    public string $class = 'btn btn-primary';

    public ?string $tableId = null;

    public ?string $emailTo = '';

    public string $type = 'xlsx';

    public string $filename = '';

    public string $buttonName = 'Export';

    public string $sheetName = 'Sheet1';

    public bool $autoDownload = false;

    public bool $downloaded = false;

    public bool $exporting = false;

    public bool $exportFinished = false;

    public bool $exportFailed = false;

    #[Locked]
    public ?string $batchJobId = null;

    public function export(string $batchJobId): void
    {
        $this->batchJobId = $this->findExportBatch($batchJobId)->id;
        $this->exportFinished = false;
        $this->exportFailed = false;
        $this->exporting = true;
        $this->downloaded = false;
    }

    public function getExportBatchProperty(): ?Batch
    {
        if (! $this->batchJobId) {
            return null;
        }

        return $this->findExportBatch($this->batchJobId);
    }

    public function updateExportProgress(): ?StreamedResponse
    {
        $this->exportFinished = $this->exportBatch->finished();
        $this->exportFailed = $this->exportBatch->hasFailures();

        if ($this->exportFinished) {
            $this->exporting = false;
            if ($this->autoDownload and ! $this->exportFailed and ! $this->downloaded) {
                $this->downloaded = true;

                return $this->downloadExport();
            }
        }

        return null;
    }

    public function downloadExport(): StreamedResponse
    {
        $batch = $this->findExportBatch((string) $this->batchJobId);
        abort_if($batch->failedJobs > 0 || ! $batch->finished(), 409, 'The export is not available for download.');

        $storedFilename = $batch->id.'.'.$this->getType();
        $disk = Storage::disk($this->getS3Disk() ?: $this->getDisk());

        // The export job uploads to the tmp directory of the s3 disk.
        if ($this->getS3Disk()) {
            $storedFilename = 'tmp/'.$storedFilename;
        }

        abort_unless($disk->exists($storedFilename), 404);

        return $disk->download($storedFilename, $this->getFilename());
    }

    /**
     * Find an export batch that was started by the current user.
     */
    protected function findExportBatch(string $batchJobId): Batch
    {
        $batch = Bus::findBatch($batchJobId);
        abort_if($batch === null || ! array_key_exists(DataTableExportJob::USER_OPTION, $batch->options), 404);

        $user = $batch->options[DataTableExportJob::USER_OPTION];
        $isOwner = (is_int($user) || is_string($user)) && (string) $user === (string) Auth::id();
        abort_unless($user === null || $isOwner, 404);

        return $batch;
    }

    protected function getType(): string
    {
        $extension = pathinfo($this->filename, PATHINFO_EXTENSION);
        if (in_array($extension, ['csv', 'xlsx'], true)) {
            return $extension;
        }

        return $this->type == 'csv' ? 'csv' : 'xlsx';
    }

    protected function getFilename(): string
    {
        if (Str::endsWith(Str::lower($this->filename), ['csv', 'xlsx'])) {
            return $this->filename;
        }

        return Str::random().'.'.$this->getType();
    }

    public function render(): Renderable
    {
        return view('datatables-export::export-button', [
            'fileType' => $this->getType(),
        ]);
    }

    protected function getDisk(): string
    {
        /** @var string $disk */
        $disk = config('datatables-export.disk', 'local');

        return $disk;
    }

    protected function getS3Disk(): string
    {
        /** @var string $disk */
        $disk = config('datatables-export.s3_disk', '');

        return $disk;
    }
}
