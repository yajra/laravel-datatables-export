<?php

namespace Yajra\DataTables\Exports\Tests;

use Illuminate\Auth\Events\Login;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Yajra\DataTables\Exports\Tests\DataTables\UsersDataTable;
use Yajra\DataTables\Exports\Tests\Models\User;
use Yajra\DataTables\Jobs\DataTableExportJob;

class ExportJobUserTest extends TestCase
{
    use RefreshDatabase;

    /** @test */
    public function a_guest_export_does_not_run_as_the_user_of_the_previous_export(): void
    {
        $owner = User::query()->firstOrFail()->getKey();

        $this->runExportJob($owner);
        $this->runExportJob(0);

        $this->assertSame([$owner, null], CurrentUserDataTable::$users);
        $this->assertFalse(Auth::hasUser());
    }

    /** @test */
    public function an_export_restores_the_user_of_the_current_request(): void
    {
        $users = User::query()->take(2)->get();
        $logins = 0;
        Event::listen(Login::class, function () use (&$logins) {
            $logins++;
        });
        $this->actingAs($users[0]);

        $this->runExportJob($users[1]->getKey());

        $this->assertSame([$users[1]->getKey()], CurrentUserDataTable::$users);
        $this->assertSame($users[0]->getKey(), Auth::id());
        $this->assertSame(0, $logins);
        $this->assertTrue(Event::hasListeners(Login::class));
    }

    /** @test */
    public function a_failed_export_does_not_keep_its_user(): void
    {
        CurrentUserDataTable::$fail = true;

        try {
            $this->runExportJob(User::query()->firstOrFail()->getKey());
            $this->fail('The export should fail.');
        } catch (RuntimeException $e) {
            $this->assertSame('Export failed.', $e->getMessage());
        }

        $this->assertFalse(Auth::hasUser());
    }

    /** @test */
    public function an_export_of_a_guest_or_a_missing_user_ignores_the_user_in_the_session(): void
    {
        $user = User::query()->firstOrFail();
        Auth::login($user);

        $this->runExportJob(0);
        $this->runExportJob(99999);

        $this->assertSame([null, null], CurrentUserDataTable::$users);
        $this->assertSame($user->getKey(), Auth::id());
        $this->assertSame($user->getKey(), Auth::guard()->getSession()->get(Auth::guard()->getName()));
    }

    /** @test */
    public function an_export_of_a_guest_ignores_the_remember_me_cookie(): void
    {
        $user = User::query()->firstOrFail();
        $user->forceFill(['remember_token' => 'token', 'password' => 'hash'])->save();
        $logins = 0;
        Event::listen(Login::class, function () use (&$logins) {
            $logins++;
        });
        $cookie = Auth::guard()->getRecallerName();
        $value = $user->getKey().'|token|hash';
        request()->cookies->set($cookie, $value);
        Auth::guard()->setRequest(request());

        $this->runExportJob(0);

        $this->assertSame([null], CurrentUserDataTable::$users);
        $this->assertSame(0, $logins);
        $this->assertSame($value, request()->cookies->get($cookie));
    }

    /** @test */
    public function an_export_does_not_see_the_request_of_the_previous_export(): void
    {
        request()->merge(['emailTo' => 'previous@example.com']);

        $this->runExportJob(0);

        $this->assertNull(request('emailTo'));
    }

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        CurrentUserDataTable::$users = [];
        CurrentUserDataTable::$fail = false;
    }

    private function runExportJob($user): void
    {
        $job = new DataTableExportJob([CurrentUserDataTable::class, []], ['export_type' => 'csv', 'exportType' => 'csv'], $user);
        $job->withBatchId('batch-id')->handle();
    }
}

class CurrentUserDataTable extends UsersDataTable
{
    public static array $users = [];

    public static bool $fail = false;

    public function query(User $user): Builder
    {
        self::$users[] = Auth::id();

        if (self::$fail) {
            throw new RuntimeException('Export failed.');
        }

        return parent::query($user);
    }
}
