<?php

namespace Yajra\DataTables\Exports\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as BaseTestCase;
use Yajra\DataTables\ButtonsServiceProvider;
use Yajra\DataTables\DataTablesServiceProvider;
use Yajra\DataTables\Exports\Tests\DataTables\UsersDataTable;
use Yajra\DataTables\Exports\Tests\Models\User;
use Yajra\DataTables\ExportServiceProvider;
use Yajra\DataTables\Facades\DataTables;
use Yajra\DataTables\HtmlServiceProvider;

abstract class TestCase extends BaseTestCase
{
    public function getAjax(string $uri, array $headers = []): TestResponse
    {
        return $this->getJson($uri, array_merge(['X-Requested-With' => 'XMLHttpRequest'], $headers));
    }

    public function postAjax(string $uri, array $headers = []): TestResponse
    {
        return $this->postJson($uri, array_merge(['X-Requested-With' => 'XMLHttpRequest'], $headers));
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->migrateDatabase();

        $this->seedDatabase();
    }

    protected function defineRoutes($router): void
    {
        $router->get('/users', fn (UsersDataTable $dataTable) => $dataTable->render('tests::users'));
    }

    protected function migrateDatabase(): void
    {
        $schemaBuilder = DB::getSchemaBuilder();
        if (! $schemaBuilder->hasTable('users')) {
            $schemaBuilder->create('users', function (Blueprint $table) {
                $table->increments('id');
                $table->string('name');
                $table->string('email');
                $table->string('password')->nullable();
                $table->rememberToken();
                $table->string('user_type')->nullable();
                $table->unsignedInteger('user_id')->nullable();
                $table->timestamps();
            });
        }
        if (! $schemaBuilder->hasTable('posts')) {
            $schemaBuilder->create('posts', function (Blueprint $table) {
                $table->increments('id');
                $table->string('title');
                $table->unsignedInteger('user_id');
                $table->timestamps();
                $table->softDeletes();
            });
        }
        if (! $schemaBuilder->hasTable('job_batches')) {
            $schemaBuilder->create('job_batches', function (Blueprint $table) {
                $table->string('id')->primary();
                $table->string('name');
                $table->integer('total_jobs');
                $table->integer('pending_jobs');
                $table->integer('failed_jobs');
                $table->text('failed_job_ids');
                $table->mediumText('options')->nullable();
                $table->integer('cancelled_at')->nullable();
                $table->integer('created_at');
                $table->integer('finished_at')->nullable();
            });
        }
    }

    protected function seedDatabase(): void
    {
        collect(range(1, 20))->each(function ($i) {
            User::query()->create([
                'name' => 'Record-'.$i,
                'email' => 'Email-'.$i.'@example.com',
            ]);
        });
    }

    /**
     * Set up the environment.
     *
     * @param  Application  $app
     */
    protected function getEnvironmentSetUp($app): void
    {
        $app['config']->set('app.key', 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=');
        $app['config']->set('app.debug', true);
        $app['config']->set('auth.defaults.guard', 'web');
        $app['config']->set('auth.providers.users', [
            'driver' => 'eloquent',
            'model' => User::class,
        ]);
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);

        View::addNamespace('tests', __DIR__.'/views');
    }

    protected function getPackageProviders($app): array
    {
        return [
            DataTablesServiceProvider::class,
            HtmlServiceProvider::class,
            ButtonsServiceProvider::class,
            ExportServiceProvider::class,
        ];
    }

    protected function getPackageAliases($app): array
    {
        return [
            'DataTables' => DataTables::class,
        ];
    }
}
