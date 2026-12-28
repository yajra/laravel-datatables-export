<?php

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

test('it only purges old export files', function () {
    Storage::fake('local');
    $disk = Storage::disk('local');
    $old = now()->subDays(5)->getTimestamp();
    $export = (string) Str::orderedUuid();
    $recentExport = (string) Str::orderedUuid();

    foreach ([$export.'.xlsx', $export.'.csv', $export.'.pdf', 'invoices.xlsx', 'users.csv', 'reports/'.$export.'.csv'] as $file) {
        $disk->put($file, 'content');
        touch($disk->path($file), $old);
    }
    $disk->put($recentExport.'.xlsx', 'content');

    $this->artisan('datatables:purge-export')->assertExitCode(0);

    $disk->assertMissing([$export.'.xlsx', $export.'.csv']);
    $disk->assertExists([$export.'.pdf', 'invoices.xlsx', 'users.csv', 'reports/'.$export.'.csv', $recentExport.'.xlsx']);
});
