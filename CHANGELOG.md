# Laravel DataTables Export Plugin CHANGELOG.

## UNRELEASED

## v11.4.5 - 2026-12-28

- fix(security): do not keep the user of a previous export job (GHSA-6qxj-x974-36fx)
- fix: only purge files created by the export #101
- fix: export csv files from the Livewire button #101
- fix: download s3 exports from the directory they are uploaded to #101

## v11.4.4 - 2026-12-28

- fix(security): verify export ownership in Livewire export button (GHSA-5ccf-wg6v-vwgf)

## v11.4.3 - 2025-04-12

- fix: use tmp path on s3 #76

## v11.4.2 - 2025-02-26

- fix: replace export request #73

## v11.4.1 - 2025-02-19

- fix: allow phpoffice v1 #72

## v11.4.0 - 2025-02-19

- feat: Support exportRender option #71
- fix: #70

## v11.3.3 - 2025-01-04

- fix: phpoffice vulnerabilities #69

## v11.3.2 - 2024-12-04

- fix: https://github.com/yajra/laravel-datatables-export/issues/68
- fix: wrong v11.3.1 tag

## v11.3.1 - 2024-11-29

- fix: November phpoffice/phpspreadsheet vulnerabilities #67
- fix #66

## v11.3.0 - 2024-10-09

- fix: `phpoffice/phpspreadsheet` vulnerabilities #64

## v11.2.0 - 2024-09-02

- fix: CVE-2024-45046 #63
- fix: #62 
- fix: yajra/laravel-datatables#3173

## v11.1.1 - 2024-04-29

- fix: pestphp require-dev #61
- bump deps 
- fix: yajra/laravel-datatables#3136

## v11.1.0 - 2024-04-29

- feat: add button name option #59

## v11.0.1 - 2024-04-16

- fix: Export button URL: Merge new with existing query params #58
- fix #57 - Handle new params with existing query params in the export button URL

## v11.0.0 - 2023-03-14

- Laravel 11.x support
- Use Pest for testing
- Add Pint and Rector for code quality
- Add GitHub Actions for CI/CD
- Fix PhpStan issues
