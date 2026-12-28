# Laravel DataTables Export Plugin

[![Laravel 13.x](https://img.shields.io/badge/Laravel-13.x-orange.svg)](http://laravel.com)
[![Latest Stable Version](https://img.shields.io/packagist/v/yajra/laravel-datatables-export.svg)](https://packagist.org/packages/yajra/laravel-datatables-export)
[![Continuous Integration](https://github.com/yajra/laravel-datatables-export/actions/workflows/continuous-integration.yml/badge.svg)](https://github.com/yajra/laravel-datatables-export/actions/workflows/continuous-integration.yml)
[![Static Analysis](https://github.com/yajra/laravel-datatables-export/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/yajra/laravel-datatables-export/actions/workflows/static-analysis.yml)
[![Total Downloads](https://img.shields.io/packagist/dt/yajra/laravel-datatables-export.svg)](https://packagist.org/packages/yajra/laravel-datatables-export)
[![License](https://img.shields.io/github/license/mashape/apistatus.svg)](https://packagist.org/packages/yajra/laravel-datatables-export)

This package is a plugin of [Laravel DataTables](https://github.com/yajra/laravel-datatables) for handling server-side
exporting using Queue and OpenSpout, with optional Livewire and DataTables button integrations.

## Requirements

- [PHP >=8.3](http://php.net/) (OpenSpout 5.x, if installed, requires PHP 8.4+)
- [Laravel 13](https://github.com/laravel/framework)
- [Laravel Livewire](https://livewire.laravel.com/) (optional)
- [OpenSpout](https://github.com/openspout/openspout/)
- [Laravel DataTables 13.x](https://github.com/yajra/laravel-datatables)
- [jQuery DataTables 2.x](http://datatables.net/)

## Documentations

- [Laravel DataTables Documentation](http://yajrabox.com/docs/laravel-datatables)

## Laravel Version Compatibility

| Laravel | Package |
|:--------|:--------|
| 8.x     | 0.x     |
| 9.x     | 1.x     |
| 10.x    | 10.x    |
| 11.x    | 11.x    |
| 12.x    | 12.x    |
| 13.x    | 13.x    |

## Quick Installation

```
composer require yajra/laravel-datatables-export:"^13.0"
```

The package also requires batch job:

```shell
php artisan queue:batches-table
php artisan migrate
```

### Configuration and Assets (Optional)

```
php artisan vendor:publish --tag=datatables-export --force
```

## Usage

### DataTables Button (No Livewire)

Publish the package assets and include the queued export button script after jQuery, DataTables, and DataTables Buttons:

```shell
php artisan vendor:publish --tag=datatables-export
```

```html
<script src="/vendor/datatables/dataTables.queuedExport.js"></script>
```

Add `WithExportQueue` to the DataTable service and configure the button with the existing HTML builder:

```php
use Yajra\DataTables\Html\Button;
use Yajra\DataTables\Html\Builder as HtmlBuilder;
use Yajra\DataTables\WithExportQueue;

class UsersDataTable extends DataTable
{
    use WithExportQueue;

    public function html(): HtmlBuilder
    {
        return $this->builder()
            ->buttons([
                Button::make([
                    'extend' => 'queuedExport',
                    'text' => 'Export Excel',
                    'exportType' => 'xlsx',
                    'filename' => 'users.xlsx',
                    'sheetName' => 'Users',
                    'autoDownload' => true,
                ]),
            ]);
    }
}
```

The button sends the table's current search, ordering, and filter parameters, displays export progress, polls the queued batch, and downloads the completed file. Supported options are `exportType`, `filename`, `sheetName`, `emailTo`, `autoDownload`, `pollInterval`, `processingText`, and `errorText`.

JavaScript callbacks can be supplied as `onStart`, `onProgress`, `onSuccess`, and `onError`. The table element also dispatches `datatables-export:start`, `datatables-export:progress`, `datatables-export:success`, and `datatables-export:error` events:

```js
document.querySelector('#users-table').addEventListener('datatables-export:success', function (event) {
    console.log(event.detail.export.download_url);
});
```

Applications may listen for the server-side `ExportStarted`, `ExportCompleted`, and `ExportFailed` events to add notifications, broadcasting, or archival workflows. Broadcasting is optional and can use an application's own authenticated private channels.

Status and download URLs use encrypted access tokens. Their lifetime defaults to 1,440 minutes and can be changed with the `token_ttl` option in `datatables-export.php`.

### Livewire Button

Install Livewire when using the Livewire component:

```shell
composer require livewire/livewire
```

1. Add the export-button livewire component on your view file that uses dataTable class.

```html

<livewire:export-button :table-id="$dataTable->getTableId()"/>
```

2. On your `DataTable` class, use `WithExportQueue`

```php
use Yajra\DataTables\WithExportQueue;

class PermissionsDataTable extends DataTable
{
    use WithExportQueue;
    
    ...
}
```

3. Run your queue worker. Ex: `php artisan queue:work`

## Purging exported files

On `app\Console\Kernel.php`, register the purge command

```php
$schedule->command('datatables:purge-export')->weekly();
```

## Export Filename

You can set the export filename by setting the property.

```html
<livewire:export-button :table-id="$dataTable->getTableId()" filename="my-table.xlsx"/>
<livewire:export-button :table-id="$dataTable->getTableId()" filename="my-table.csv"/>

<livewire:export-button :table-id="$dataTable->getTableId()" :filename="$filename"/>
```

## Export Button Name

You can set the export button name by setting the `buttonName` property.

```html
<!-- Examples demonstrating how to customize the button name for different scenarios -->
<livewire:export-button :table-id="$dataTable->getTableId()" type="xlsx" buttonName="Export Excel"/>
<livewire:export-button :table-id="$dataTable->getTableId()" type="csv"  buttonName="Export CSV"/>

```

## Export Type

You can set the export type by setting the property to `csv` or `xlsx`. Default value is `xlsx`.

```html

<livewire:export-button :table-id="$dataTable->getTableId()" type="xlsx"/>
<livewire:export-button :table-id="$dataTable->getTableId()" type="csv"/>
```

## Set Excel Sheet Name

Option 1: You can set the Excel sheet name by setting the property.

```html

<livewire:export-button :table-id="$dataTable->getTableId()" sheet-name="Monthly Report"/>
```

Option 2: You can also set the Excel sheet name by overwriting the method.

```php
protected function sheetName() : string
{
    return "Yearly Report";
}
```

## Avoiding Duplicate Rows

The default `lazy` method runs one query per chunk. If the export is ordered by a column with repeated values, the
database may return those rows in a different order for each chunk, which leads to duplicate and missing rows.

To prevent this, the primary key is added as the last order, after the order selected by the user. Eloquent queries use the
key of the model when the table has that column. Other queries use the primary key of the table. Queries that use `groupBy`
are ordered by the grouped columns.

No order is added to queries that use `distinct`, `union`, a raw `groupBy`, an aggregate or a subquery as the table, or when
no primary key is found for the table. For those queries, set a unique column on your DataTable class. Also set it for a
one-to-many join, where the primary key is repeated. The column is added before the primary key, so with the key of the joined
table each row is unique:

```php
public function exportUniqueColumn(): ?string
{
    return 'posts.id';
}
```

If one column is not enough, for example when joining many tables, set `method` to `cursor` in `datatables-export.php` to export using a single query.

## Formatting Columns

You can format the column by setting it via Column definition on you DataTable service class.

```php
Column::make('mobile')->exportFormat('00000000000'),
```

The format above will treat mobile numbers as text with leading zeroes.

## Numeric Fields Formatting

The package will auto-detect numeric fields and can be used with custom formats.

```php
Column::make('total')->exportFormat('0.00'),
Column::make('count')->exportFormat('#,##0'),
Column::make('average')->exportFormat('#,##0.00'),
```

## Date Fields Formatting

The package will auto-detect date fields when used with a valid format or is a DateTime instance.

```php
Column::make('report_date')->exportFormat('mm/dd/yyyy'),
Column::make('created_at'),
Column::make('updated_at')->exportFormat(NumberFormat::FORMAT_DATE_DATETIME),
```

## Valid Date Formats

Valid date formats can be adjusted on `datatables-export.php` config file.

```php
    'date_formats' => [
        'mm/dd/yyyy',
        NumberFormat::FORMAT_DATE_DATETIME,
        NumberFormat::FORMAT_DATE_YYYYMMDD,
        NumberFormat::FORMAT_DATE_XLSX22,
        NumberFormat::FORMAT_DATE_DDMMYYYY,
        NumberFormat::FORMAT_DATE_DMMINUS,
        NumberFormat::FORMAT_DATE_DMYMINUS,
        NumberFormat::FORMAT_DATE_DMYSLASH,
        NumberFormat::FORMAT_DATE_MYMINUS,
        NumberFormat::FORMAT_DATE_TIME1,
        NumberFormat::FORMAT_DATE_TIME2,
        NumberFormat::FORMAT_DATE_TIME3,
        NumberFormat::FORMAT_DATE_TIME4,
        NumberFormat::FORMAT_DATE_TIME5,
        NumberFormat::FORMAT_DATE_TIME6,
        NumberFormat::FORMAT_DATE_TIME7,
        NumberFormat::FORMAT_DATE_XLSX14,
        NumberFormat::FORMAT_DATE_XLSX15,
        NumberFormat::FORMAT_DATE_XLSX16,
        NumberFormat::FORMAT_DATE_XLSX17,
        NumberFormat::FORMAT_DATE_YYYYMMDD2,
        NumberFormat::FORMAT_DATE_YYYYMMDDSLASH,
    ]
```

## Force Numeric Field As Text Format

Option to force auto-detected numeric value as text format.

```php
Column::make('id')->exportFormat('@'),
Column::make('id')->exportFormat(NumberFormat::FORMAT_GENERAL),
Column::make('id')->exportFormat(NumberFormat::FORMAT_TEXT),
```

## Auto Download

Option to automatically download the exported file.

```html

<livewire:export-button :table-id="$dataTable->getTableId()" filename="my-table.xlsx" auto-download="true"/>
```

## Contributing

Please see [CONTRIBUTING](https://github.com/yajra/laravel-datatables-export/blob/master/.github/CONTRIBUTING.md) for
details.

## Security

If you discover any security related issues, please email [aqangeles@gmail.com](mailto:aqangeles@gmail.com) instead of
using the issue tracker.

## Credits

- [Arjay Angeles](https://github.com/yajra)
- [All Contributors](https://github.com/yajra/laravel-datatables-export/graphs/contributors)
- [Laravel Daily](https://github.com/LaravelDaily/Laravel-Excel-Export-Import-Large-Files)

## License

The MIT License (MIT). Please
see [License File](https://github.com/yajra/laravel-datatables-export/blob/master/LICENSE.md) for more information.
