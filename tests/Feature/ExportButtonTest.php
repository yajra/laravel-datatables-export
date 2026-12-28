<?php

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Yajra\DataTables\Exports\Tests\Models\User;
use Yajra\DataTables\Livewire\ExportButtonComponent;

beforeEach(function () {
    Storage::fake('local');
});

test('the export button downloads an export of the current user', function () {
    $this->actingAs(User::query()->firstOrFail());
    $batchId = $this->getAjax('/users?action=exportQueue&exportType=csv')->getContent();

    Livewire::test(ExportButtonComponent::class, ['tableId' => 'users-table', 'filename' => 'my-table.csv'])
        ->call('export', $batchId)
        ->call('updateExportProgress')
        ->assertSet('exportFinished', true)
        ->call('downloadExport')
        ->assertFileDownloaded('my-table.csv', Storage::disk('local')->get($batchId.'.csv'));
});

test('the export button downloads automatically', function () {
    $batchId = $this->getAjax('/users?action=exportQueue')->getContent();

    Livewire::test(ExportButtonComponent::class, ['filename' => 'my-table.xlsx', 'autoDownload' => true])
        ->call('export', $batchId)
        ->call('updateExportProgress')
        ->assertFileDownloaded('my-table.xlsx');
});

test('the export button rejects an export of another user', function () {
    $owner = User::query()->firstOrFail();
    $this->actingAs($owner);
    $batchId = $this->getAjax('/users?action=exportQueue')->getContent();
    $component = Livewire::test(ExportButtonComponent::class)->call('export', $batchId);

    $this->actingAs(User::query()->whereKeyNot($owner->getKey())->firstOrFail());
    $component->call('downloadExport')->assertNotFound();
    Livewire::test(ExportButtonComponent::class)->call('export', $batchId)->assertNotFound();
});

test('the export button only accepts export batches', function (string $filename, string $id) {
    Storage::disk('local')->put('reports/salary.csv', 'secret');

    Livewire::test(ExportButtonComponent::class, ['filename' => $filename])
        ->call('export', $id)
        ->assertNotFound();
})->with([
    'file name' => ['x.csv', 'reports/salary'],
    'file name with extension' => ['csv', 'reports/salary.csv/'],
    'other batch' => ['x.csv', fn () => Bus::batch([])->name('other')->dispatch()->id],
]);

test('the export button does not take the batch id from the browser', function () {
    Livewire::test(ExportButtonComponent::class)->set('batchJobId', 'reports/salary');
})->throws(CannotUpdateLockedPropertyException::class);

test('the export button does not download unfinished or missing exports', function () {
    $batchId = $this->getAjax('/users?action=exportQueue')->getContent();
    $component = Livewire::test(ExportButtonComponent::class)->call('export', $batchId);

    DB::table('job_batches')->where('id', $batchId)->update(['pending_jobs' => 1, 'finished_at' => null]);
    $component->call('downloadExport')->assertStatus(409);

    DB::table('job_batches')->where('id', $batchId)->update(['pending_jobs' => 0, 'finished_at' => time()]);
    Storage::disk('local')->delete($batchId.'.xlsx');
    Livewire::test(ExportButtonComponent::class)->call('export', $batchId)->call('downloadExport')->assertNotFound();
});

test('the export button reports a failed export without downloading it', function () {
    $batchId = $this->getAjax('/users?action=exportQueue')->getContent();
    DB::table('job_batches')->where('id', $batchId)->update(['pending_jobs' => 1, 'failed_jobs' => 1]);

    Livewire::test(ExportButtonComponent::class, ['filename' => 'my-table.xlsx', 'autoDownload' => true])
        ->call('export', $batchId)
        ->call('updateExportProgress')
        ->assertOk()
        ->assertSet('exportFailed', true)
        ->assertSet('exporting', false)
        ->assertSet('downloaded', false);
});

test('the export button supports stringable user ids', function () {
    $user = User::query()->firstOrFail();
    $id = (string) $user->getKey();
    $this->actingAs(new class($id) extends User
    {
        public function __construct(private readonly string $identifier = '')
        {
            parent::__construct();
        }

        public function getAuthIdentifier(): mixed
        {
            return str($this->identifier);
        }
    });
    Bus::fake();
    $batchId = $this->getAjax('/users?action=exportQueue')->assertOk()->getContent();

    expect(Bus::findBatch($batchId)?->options['datatables-export.user'] ?? null)->toBe($id);
});

test('the export button downloads from the s3 disk', function () {
    Storage::fake('s3');
    config(['datatables-export.s3_disk' => 's3']);
    $batchId = $this->getAjax('/users?action=exportQueue')->getContent();
    $file = $batchId.'.xlsx';
    Storage::disk('local')->delete($file);

    Livewire::test(ExportButtonComponent::class, ['filename' => 'my-table.xlsx'])
        ->call('export', $batchId)
        ->call('downloadExport')
        ->assertFileDownloaded('my-table.xlsx', Storage::disk('s3')->get('tmp/'.$file));
});
