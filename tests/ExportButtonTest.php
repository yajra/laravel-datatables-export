<?php

namespace Yajra\DataTables\Exports\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Yajra\DataTables\Exports\Tests\DataTables\UsersDataTable;
use Yajra\DataTables\Exports\Tests\Models\User;
use Yajra\DataTables\Livewire\ExportButtonComponent;

class ExportButtonTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function it_downloads_an_export_of_the_current_user(): void
    {
        $this->actingAs(User::query()->firstOrFail());
        $batchId = $this->startExport('csv');

        Livewire::test(ExportButtonComponent::class, ['tableId' => 'users-table', 'filename' => 'my-table.csv'])
            ->call('export', $batchId)
            ->call('updateExportProgress')
            ->assertSet('exportFinished', true)
            ->call('downloadExport')
            ->assertFileDownloaded('my-table.csv', Storage::disk('local')->get($batchId.'.csv'));
    }

    /** @test */
    public function it_downloads_automatically(): void
    {
        $batchId = $this->startExport();

        Livewire::test(ExportButtonComponent::class, ['tableId' => 'users-table', 'filename' => 'my-table.xlsx', 'autoDownload' => true])
            ->call('export', $batchId)
            ->call('updateExportProgress')
            ->assertFileDownloaded('my-table.xlsx');
    }

    /** @test */
    public function it_rejects_an_export_of_another_user(): void
    {
        $owner = User::query()->firstOrFail();
        $this->actingAs($owner);
        $batchId = $this->startExport();
        $component = Livewire::test(ExportButtonComponent::class, ['tableId' => 'users-table'])->call('export', $batchId);

        $this->actingAs(User::query()->whereKeyNot($owner->getKey())->firstOrFail());
        $component->call('downloadExport')->assertStatus(404);
        Livewire::test(ExportButtonComponent::class, ['tableId' => 'users-table'])
            ->call('export', $batchId)
            ->assertStatus(404);
    }

    /** @test */
    public function it_only_accepts_export_batches(): void
    {
        Storage::disk('local')->put('reports/salary.csv', 'secret');
        $otherBatch = Bus::batch([])->name('other')->dispatch()->id;

        foreach ([['x.csv', 'reports/salary'], ['csv', 'reports/salary.csv/'], ['x.csv', $otherBatch]] as [$filename, $id]) {
            Livewire::test(ExportButtonComponent::class, ['tableId' => 'users-table', 'filename' => $filename])
                ->call('export', $id)
                ->assertStatus(404);
        }
    }

    /** @test */
    public function it_does_not_download_a_batch_id_set_by_the_browser(): void
    {
        Storage::disk('local')->put('reports/salary.csv', 'secret');

        // Locked properties exist since Livewire 3, Livewire 2 relies on the ownership check.
        if (class_exists(CannotUpdateLockedPropertyException::class)) {
            $this->expectException(CannotUpdateLockedPropertyException::class);
        }

        Livewire::test(ExportButtonComponent::class, ['tableId' => 'users-table', 'filename' => 'x.csv'])
            ->set('batchJobId', 'reports/salary')
            ->call('downloadExport')
            ->assertStatus(404);
    }

    /** @test */
    public function it_does_not_download_unfinished_or_missing_exports(): void
    {
        $batchId = $this->startExport();
        $component = Livewire::test(ExportButtonComponent::class, ['tableId' => 'users-table'])->call('export', $batchId);

        DB::table('job_batches')->where('id', $batchId)->update(['pending_jobs' => 1, 'finished_at' => null]);
        $component->call('downloadExport')->assertStatus(409);

        DB::table('job_batches')->where('id', $batchId)->update(['pending_jobs' => 0, 'finished_at' => time()]);
        Storage::disk('local')->delete($batchId.'.xlsx');
        Livewire::test(ExportButtonComponent::class, ['tableId' => 'users-table'])
            ->call('export', $batchId)
            ->call('downloadExport')
            ->assertStatus(404);
    }

    /** @test */
    public function it_reports_a_failed_export_without_downloading_it(): void
    {
        $batchId = $this->startExport();
        DB::table('job_batches')->where('id', $batchId)->update(['pending_jobs' => 1, 'failed_jobs' => 1]);

        Livewire::test(ExportButtonComponent::class, ['tableId' => 'users-table', 'filename' => 'my-table.xlsx', 'autoDownload' => true])
            ->call('export', $batchId)
            ->call('updateExportProgress')
            ->assertStatus(200)
            ->assertSet('exportFailed', true)
            ->assertSet('exporting', false)
            ->assertSet('downloaded', false);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->app['router']->get('/users', function (UsersDataTable $dataTable) {
            return $dataTable->render('tests::users');
        });
    }

    private function startExport(string $type = 'xlsx'): string
    {
        return $this->getAjax('/users?action=exportQueue&exportType='.$type)->assertOk()->getContent();
    }
}
