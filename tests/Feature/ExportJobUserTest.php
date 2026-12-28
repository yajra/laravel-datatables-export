<?php

use Illuminate\Auth\Events\Login;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Yajra\DataTables\Exports\Tests\DataTables\UsersDataTable;
use Yajra\DataTables\Exports\Tests\Models\User;
use Yajra\DataTables\Jobs\DataTableExportJob;

beforeEach(function () {
    Storage::fake('local');
    CurrentUserDataTable::$users = [];
    CurrentUserDataTable::$fail = false;
});

test('a guest export does not run as the user of the previous export', function () {
    $owner = User::query()->firstOrFail()->getKey();

    runExportJob($owner);
    runExportJob(null);

    $this->assertSame([$owner, null], CurrentUserDataTable::$users);
    $this->assertFalse(Auth::hasUser());
});

test('an export restores the user of the current request', function () {
    $users = User::query()->take(2)->get();
    $logins = 0;
    Event::listen(Login::class, function () use (&$logins) {
        $logins++;
    });
    $this->actingAs($users[0]);

    runExportJob($users[1]->getKey());

    $this->assertSame([$users[1]->getKey()], CurrentUserDataTable::$users);
    $this->assertSame($users[0]->getKey(), Auth::id());
    $this->assertSame(0, $logins);
    $this->assertTrue(Event::hasListeners(Login::class));
});

test('a failed export does not keep its user', function () {
    CurrentUserDataTable::$fail = true;

    try {
        runExportJob(User::query()->firstOrFail()->getKey());
        $this->fail('The export should fail.');
    } catch (RuntimeException $e) {
        $this->assertSame('Export failed.', $e->getMessage());
    }

    $this->assertFalse(Auth::hasUser());
});

test('an export of a guest or a missing user ignores the user in the session', function () {
    $user = User::query()->firstOrFail();
    Auth::login($user);

    runExportJob(null);
    runExportJob(99999);

    $this->assertSame([null, null], CurrentUserDataTable::$users);
    $this->assertSame($user->getKey(), Auth::id());
    $this->assertSame($user->getKey(), Auth::guard()->getSession()->get(Auth::guard()->getName()));
});

test('an export of a guest ignores the remember me cookie', function () {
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

    runExportJob(null);

    $this->assertSame([null], CurrentUserDataTable::$users);
    $this->assertSame(0, $logins);
    $this->assertSame($value, request()->cookies->get($cookie));
});

test('an export does not see the request of the previous export', function () {
    request()->merge(['emailTo' => 'previous@example.com']);

    runExportJob(null);

    $this->assertNull(request('emailTo'));
});

function runExportJob(int|string|null $user): void
{
    $job = new DataTableExportJob([CurrentUserDataTable::class, []], ['export_type' => 'csv', 'exportType' => 'csv'], $user);
    $job->withBatchId('batch-id')->handle();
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
