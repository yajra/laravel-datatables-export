<?php

namespace Yajra\DataTables\Exports\Tests;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PurgeExportTest extends TestCase
{
    /** @test */
    public function it_only_purges_old_export_files(): void
    {
        Storage::fake('local');
        $disk = Storage::disk('local');
        $old = now()->subDays(5)->getTimestamp();
        $export = (string) Str::orderedUuid();
        $oldExports = [$export.'.xlsx', $export.'.csv'];
        $otherFiles = [$export.'.pdf', 'invoices.xlsx', 'users.csv', 'reports/'.$export.'.csv'];
        $recentExport = Str::orderedUuid().'.xlsx';

        foreach (array_merge($oldExports, $otherFiles) as $file) {
            $disk->put($file, 'content');
            touch($disk->path($file), $old);
        }
        $disk->put($recentExport, 'content');

        $this->artisan('datatables:purge-export')->assertExitCode(0);

        $disk->assertMissing($oldExports);
        $disk->assertExists(array_merge($otherFiles, [$recentExport]));
    }
}
