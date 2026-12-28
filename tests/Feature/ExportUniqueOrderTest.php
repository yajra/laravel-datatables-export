<?php

use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Illuminate\Database\SqlServerConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Yajra\DataTables\EloquentDataTable;
use Yajra\DataTables\Exports\Tests\Models\User;
use Yajra\DataTables\Html\Column;
use Yajra\DataTables\Jobs\DataTableExportJob;
use Yajra\DataTables\QueryDataTable;
use Yajra\DataTables\Services\DataTable;
use Yajra\DataTables\Support\SqlColumn;
use Yajra\DataTables\Support\UniqueOrder;
use Yajra\DataTables\WithExportQueue;

beforeEach(function () {
    Storage::fake('local');
    config()->set('datatables-export.chunk', 5);
    UniqueOrderDataTable::$source = null;
    UniqueOrderDataTable::$uniqueColumn = null;
});

test('it exports each row once when the order has equal values', function (Closure $source, ?string $uniqueColumn) {
    User::query()->update(['name' => 'Same']);

    changeOrderAfterFirstChunk();

    $rows = exportUniqueOrder($source, $uniqueColumn, orderByName());

    expect(Schema::hasIndex('users', 'users_name_id'))->toBeTrue()
        ->and(array_map(intval(...), array_column($rows, 0)))->toBe(range(1, 20));
})->with([
    'eloquent' => [User::query(...), null],
    'query builder' => [fn () => DB::table('users'), null],
    'query builder with custom column' => [fn () => DB::table('users'), 'id'],
]);

test('it orders by the unique column last', function (Closure $source, ?string $uniqueColumn, array $request, string $order) {
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries) {
        if (str_contains($query->sql, 'limit 5')) {
            $queries[] = $query->sql;
        }
    });

    exportUniqueOrder($source, $uniqueColumn, $request);

    expect($queries)->not->toBeEmpty()
        ->and(str($queries[0])->after(' order by ')->before(' limit ')->toString())->toBe($order);
})->with([
    'no order' => [User::query(...), null, [], '"users"."id" asc'],
    'requested order' => [User::query(...), null, fn () => orderByName(), '"users"."name" asc, "users"."id" asc'],
    'requested key order' => [User::query(...), null, fn () => orderByName(0, 'desc'), '"users"."id" desc'],
    'key order' => [fn () => User::query()->orderByDesc('users.id'), null, [], '"users"."id" desc'],
    'table alias' => [fn () => User::query()->from('users as u')->orderBy('name'), null, [], '"name" asc, "u"."id" asc'],
    'scope order' => [
        fn () => User::query()->withGlobalScope('order', fn ($query) => $query->orderBy('email')),
        null,
        [],
        '"email" asc, "users"."id" asc',
    ],
    'distinct' => [fn () => User::query()->distinct()->orderBy('name'), null, [], '"name" asc'],
    'raw distinct' => [fn () => User::query()->selectRaw('distinct name')->orderBy('name'), null, [], '"name" asc'],
    'raw key order' => [fn () => User::query()->orderByRaw('users.id desc'), null, [], 'users.id desc'],
    'raw order of many columns' => [fn () => User::query()->orderByRaw('name asc, id desc'), null, [], 'name asc, id desc'],
    'raw function order' => [
        fn () => User::query()->orderByRaw('coalesce(name, id) desc'),
        null,
        [],
        'coalesce(name, id) desc, "users"."id" asc',
    ],
    'raw nested function order' => [
        fn () => User::query()->orderByRaw('coalesce(user_id, id, abs(user_id))'),
        null,
        [],
        'coalesce(user_id, id, abs(user_id)), "users"."id" asc',
    ],
    'key alias order' => [
        fn () => User::query()->select('*', 'users.id as user_key')->orderBy('user_key'),
        null,
        [],
        '"user_key" asc',
    ],
    'joined order' => [
        fn () => User::query()->select('users.*')->leftJoin('posts', 'posts.user_id', '=', 'users.id')->orderBy('name'),
        null,
        [],
        '"name" asc, "users"."id" asc',
    ],
    'missing key column' => [
        fn () => (new User)->setKeyName('missing')->newQuery()->orderBy('name'),
        null,
        [],
        '"name" asc, "users"."id" asc',
    ],
    'composite model key' => [
        fn () => compositeKeyUser()->newQuery()->orderBy('name'),
        null,
        [],
        '"name" asc, "users"."id" asc',
    ],
    'nested expression order' => [
        fn () => User::query()->orderByRaw(DB::raw('name desc')),
        null,
        [],
        'name desc, "users"."id" asc',
    ],
    'nested expression select' => [
        fn () => User::query()->selectRaw(DB::raw('id, name'))->orderBy('name'),
        null,
        [],
        '"name" asc, "users"."id" asc',
    ],
    'order of key values' => [
        fn () => User::query()->inOrderOf('id', [3, 1]),
        null,
        [],
        'case when "id" = ? then 0 when "id" = ? then 1 else 2 end, "users"."id" asc',
    ],
    'position of the key' => [fn () => User::query()->select('name', 'id')->orderByRaw('2 desc'), null, [], '2 desc'],
    'position of another column' => [
        fn () => User::query()->select('name', 'id')->orderByRaw('1'),
        null,
        [],
        '1, "users"."id" asc',
    ],
    'expression key order' => [fn () => User::query()->orderBy(DB::raw('users.id')), null, [], 'users.id asc'],
    'group by' => [fn () => User::query()->select('name')->groupBy('name')->orderBy('name'), null, [], '"name" asc'],
    'group by many columns' => [
        fn () => DB::table('users')->select('name', 'email')->groupBy('name', 'email')->orderBy('name'),
        null,
        [],
        '"name" asc, "email" asc',
    ],
    'group by a column with the name of another output' => [
        fn () => DB::table('users')->selectRaw('lower(name) as name')->groupBy('name')->orderBy('name'),
        null,
        [],
        '"name" asc, "users"."name" asc',
    ],
    'group by an alias' => [
        fn () => DB::table('users')->selectRaw('lower(email) as address, max(name) as name')->groupBy('address')->orderBy('name'),
        null,
        [],
        '"name" asc, "address" asc',
    ],
    'alias of another column without as' => [
        fn () => DB::table('users')->selectRaw('name id, email')->orderBy('id'),
        null,
        [],
        '"id" asc, "users"."id" asc',
    ],
    'group by with a join and a column with the name of another output' => [
        fn () => DB::table('users')->join('posts', 'posts.user_id', '=', 'users.id')
            ->selectRaw('lower(name) as name')->groupBy('name')->orderBy('name'),
        null,
        [],
        '"name" asc, "users"."name" asc',
    ],
    'raw group by' => [
        fn () => DB::table('users')->select('name')->groupByRaw('name, email')->orderBy('name'),
        null,
        [],
        '"name" asc',
    ],
    'custom column' => [
        fn () => User::query()->orderBy('name'),
        'email',
        [],
        '"name" asc, "email" asc, "users"."id" asc',
    ],
    'query builder' => [fn () => DB::table('users')->orderBy('name'), null, [], '"name" asc, "users"."id" asc'],
    'query builder with no order' => [fn () => DB::table('users'), null, [], '"users"."id" asc'],
    'query builder with table alias' => [
        fn () => DB::table('users as u')->orderBy('name'),
        null,
        [],
        '"name" asc, "u"."id" asc',
    ],
    'query builder with subquery' => [
        fn () => DB::query()->fromSub(DB::table('users'), 'u')->orderBy('name'),
        null,
        [],
        '"name" asc',
    ],
    'aggregate' => [
        fn () => DB::table('users')->selectRaw('count(*) as name')->orderBy('name'),
        null,
        [],
        '"name" asc',
    ],
    'window aggregate' => [
        fn () => DB::table('users')->selectRaw('*, count(*) over () as total')->orderBy('name'),
        null,
        [],
        '"name" asc, "users"."id" asc',
    ],
    'query builder with custom column' => [fn () => DB::table('users'), 'users.id', [], '"users"."id" asc'],
]);

test('it exports each row of a left join once', function () {
    User::query()->update(['name' => 'Same']);
    DB::table('posts')->insert(array_map(fn (int $id) => ['title' => 'Post', 'user_id' => $id % 2 + 1], range(1, 12)));
    changeOrderAfterFirstChunk();

    $rows = exportUniqueOrder(fn () => DB::table('users')
        ->leftJoin('posts', 'posts.user_id', '=', 'users.id')
        ->select('users.id', 'users.name', 'posts.id as email')
        ->orderBy('users.name'), 'posts.id', []);

    expect(Schema::hasIndex('users', 'users_name_id'))->toBeTrue()
        ->and($rows)->toHaveCount(30)
        ->and(array_unique($rows, SORT_REGULAR))->toHaveCount(30);
});

test('it orders by all columns of a composite primary key', function () {
    DB::statement('create table members (team_id integer, id integer, name text, email text, primary key (team_id, id))');
    DB::table('members')->insert(['team_id' => 1, 'id' => 1, 'name' => 'Same', 'email' => 'a@example.com']);
    DB::enableQueryLog();

    exportUniqueOrder(fn () => DB::table('members')->orderBy('name'), null, []);

    expect(array_column(DB::getQueryLog(), 'query'))
        ->toContain('select * from "members" order by "name" asc, "members"."team_id" asc, "members"."id" asc limit 5 offset 0');
});

test('it orders a table with a space in its name', function (bool $hasOtherTable) {
    DB::statement('create table "order details" (id integer primary key, name text)');
    DB::table('order details')->insert(['id' => 1, 'name' => 'Same']);
    if ($hasOtherTable) {
        DB::statement('create table "order" (id integer primary key)');
    }

    $query = DB::table('order details')->orderBy('name');
    UniqueOrder::apply($query);
    $modelQuery = (new User)->setTable('order details')->newQuery()->orderBy('name');
    UniqueOrder::apply($modelQuery);

    expect($query->toSql())->toEndWith('order by "name" asc, "order details"."id" asc')
        ->and($modelQuery->toSql())->toBe($query->toSql())
        ->and($query->get())->toHaveCount(1);
})->with([false, true]);

test('it orders by the whole primary key when the model key is only a part of it', function () {
    DB::statement('create table members (team_id integer, id integer, name text, primary key (team_id, id))');
    $query = (new User)->setTable('members')->setKeyName('team_id')->newQuery()->orderBy('name');

    UniqueOrder::apply($query);

    expect($query->toSql())->toEndWith('order by "name" asc, "members"."team_id" asc, "members"."id" asc');
});

test('it does not repeat a grouped or aliased column on SQL Server', function (Closure $build, ?string $column, string $order) {
    $schema = Mockery::mock(SchemaBuilder::class);
    $schema->shouldReceive('getCurrentSchemaListing')->andReturn(null);
    $schema->shouldReceive('getColumnListing')->andReturn(['id', 'name']);
    $schema->shouldReceive('hasColumn')->andReturnUsing(
        fn (string $table, string $column) => $table === 'users' && in_array($column, ['id', 'name']),
    );
    $schema->shouldReceive('getIndexes')->andReturn([['primary' => true, 'columns' => ['id']]]);
    $query = $build(sqlServerConnection($schema));

    UniqueOrder::apply($query, $column);

    expect(str($query->toSql())->after(' order by ')->toString())->toBe($order);
})->with([
    'group with join' => [
        fn ($db) => joinPosts($db)->select('name')->groupBy('name')->orderBy('users.name'),
        null,
        '[users].[name] asc',
    ],
    'aliased group with join' => [
        fn ($db) => joinPosts($db)->select('users.name as n')->groupBy('name')->orderBy('n'),
        null,
        '[n] asc',
    ],
    'unqualified custom column with join' => [
        fn ($db) => joinPosts($db)->select('users.*')->orderBy('users.id'),
        'id',
        '[users].[id] asc',
    ],
    'custom alias' => [
        fn ($db) => $db->table('users')->select('users.id as k')->orderBy('users.id'),
        'k',
        '[users].[id] asc',
    ],
    'position with a wildcard' => [fn ($db) => $db->table('users')->orderByRaw('1'), null, '1'],
    'same json path' => [
        fn ($db) => $db->table('users')->groupBy('meta->a')->orderBy('meta->a'),
        null,
        "json_value([meta], '$.\"a\"') asc",
    ],
    'other json path' => [
        fn ($db) => $db->table('users')->groupBy('meta->a')->orderBy('meta->b'),
        null,
        "json_value([meta], '$.\"b\"') asc, json_value([meta], '$.\"a\"') asc",
    ],
]);

test('it orders by columns with a space in their name', function () {
    DB::statement('create table legacy ("order id" integer primary key, "order id type" text)');

    $byKey = DB::table('legacy')->orderBy('legacy.order id');
    $byRawKey = DB::table('legacy')->orderByRaw('"order id" desc');
    $byType = DB::table('legacy')->orderBy('order id type');
    array_map(UniqueOrder::apply(...), [$byKey, $byRawKey, $byType]);

    expect($byKey->toSql())->toEndWith('order by "legacy"."order id" asc')
        ->and($byRawKey->toSql())->toEndWith('order by "order id" desc')
        ->and($byType->toSql())->toEndWith('order by "order id type" asc, "legacy"."order id" asc');
});

test('it does not use the server name of a table for the column', function () {
    $query = (new User)->setTable('srv.db.dbo.users')->newQuery()->orderBy('name');
    UniqueOrder::apply($query);

    expect($query->toSql())->toEndWith('order by "name" asc, "users"."id" asc');
});

test('it splits the alias of a column', function (string $sql, string $source, ?string $alias) {
    $column = new SqlColumn($sql);

    expect([$column->source, $column->alias])->toBe([$source, $alias]);
})->with([
    ['users.id as "key"', 'users.id', 'key'],
    ['"unit price"', 'unit price', null],
    ['"users"."name" "id"', 'users.name', 'id'],
    ['cast(id as int)', 'cast(id as int)', null],
    ['cast(id as int) as total', 'cast(id as int)', 'total'],
    ['max(id) total', 'max(id)', 'total'],
    ['price + id', 'price + id', null],
    ['distinct id', 'distinct id', null],
    ['active and id', 'active and id', null],
    ['band id', 'band', 'id'],
    ['case when id = 1 then 2 end', 'case when id = 1 then 2 end', null],
]);

test('it does not order a view by a missing key', function () {
    DB::statement('create view user_names as select name, email from users');
    DB::enableQueryLog();

    exportUniqueOrder(fn () => (new User)->setTable('user_names')->newQuery()->orderBy('name'), null, []);

    expect(array_column(DB::getQueryLog(), 'query'))
        ->toContain('select * from "user_names" order by "name" asc limit 5 offset 0');
});

test('it applies global scopes once', function () {
    $source = fn () => User::query()->withGlobalScope('first', fn ($query) => $query->where('id', '<=', 7));

    expect(exportUniqueOrder($source, null, []))->toHaveCount(7);
});

test('it does not repeat an order column on SQL Server', function (Closure $build, string $column, bool $isOrdered) {
    $query = $build(new SqlServerConnection(fn () => null));
    $orders = count($query->orders);

    UniqueOrder::apply($query, $column);
    expect($query->orders)->toHaveCount($isOrdered ? $orders : $orders + 1);
})->with([
    'unqualified key with join' => [fn ($db) => joinPosts($db)->orderByRaw('[id] asc'), 'users.id', true],
    'other column with join' => [fn ($db) => joinPosts($db)->orderByRaw('[id] asc'), 'users.email', false],
    'alias of another column' => [
        fn ($db) => joinPosts($db)->select('posts.title', 'posts.id as id')->orderByRaw('[id] asc'),
        'users.id',
        false,
    ],
    'output name of another column' => [
        fn ($db) => joinPosts($db)->select('posts.id')->orderByRaw('[id] asc'),
        'users.id',
        false,
    ],
    'joined table with the same name in another schema' => [
        fn ($db) => $db->table('users')->join('archive.users', 'archive.users.id', '=', 'users.id')
            ->orderBy('archive.users.id'),
        'users.id',
        false,
    ],
    'unqualified custom column' => [fn ($db) => $db->table('users')->orderBy('users.id'), 'id', true],
    'table with schema' => [fn ($db) => $db->table('sales.orders')->orderBy('orders.id'), 'sales.orders.id', true],
    'same table in another schema' => [
        fn ($db) => $db->table('sales.orders')->join('archive.orders', 'archive.orders.id', '=', 'sales.orders.id')
            ->orderBy('archive.orders.id'),
        'sales.orders.id',
        false,
    ],
    'order with schema' => [fn ($db) => $db->table('orders')->orderBy('dbo.orders.id'), 'orders.id', true],
]);

test('it checks which table selects the unqualified key on SQL Server', function (array $select, bool $hasColumn, bool $isOrdered) {
    $schema = Mockery::mock(SchemaBuilder::class);
    $schema->shouldReceive('getCurrentSchemaListing')->andReturn(null);
    $schema->shouldReceive('getColumnListing')->with('users')->andReturn([]);
    $schema->shouldReceive('getColumnListing')->with('dbo.users')->andReturn(['id', 'name']);
    $schema->shouldReceive('getIndexes')->with('dbo.users')->andReturn([['primary' => true, 'columns' => ['id']]]);
    $schema->shouldReceive('getColumnListing')->with('posts')->andReturn(['user_id']);
    $schema->shouldReceive('hasColumn')->with('posts', 'id')->andReturn($hasColumn);
    $connection = sqlServerConnection($schema);

    $query = $connection->table('users')->join('posts as p', 'p.user_id', '=', 'users.id')->select($select)->orderBy('id');
    UniqueOrder::apply($query);

    expect($query->toSql())->toEndWith($isOrdered ? 'order by [id] asc' : 'order by [id] asc, [users].[id] asc');
})->with([
    'other table' => [['p.*', 'users.name'], true, false],
    'other table without the column' => [['p.*', 'users.name'], false, true],
    'key table' => [['users.*', 'p.title'], true, true],
    'all tables' => [['*'], true, true],
]);

test('it detects aggregates of all rows', function (string $select, bool $expected) {
    $query = DB::table('users')->selectRaw($select);
    UniqueOrder::apply($query);

    expect($query->orders)->toBe($expected ? null : [['column' => 'users.id', 'direction' => 'asc']]);
})->with([
    ['count(*) as total', true],
    ['coalesce(sum(user_id), 0) as total', true],
    ['round(avg(user_id), 2)', true],
    ["string_agg(name, ',')", true],
    ["string_agg(name, ' (')", true],
    ["concat(name, ' count(', email, ')')", false],
    ['sum(count(*)) over ()', true],
    ['name, (select max(id) from posts) + sum(user_id)', true],
    ['percentile_cont(0.5) within group (order by user_id)', true],
    ['percentile_cont(0.5) within group (order by user_id) over (partition by name)', false],
    ['cast(user_id as integer) as total', false],
    ['sum(user_id) over (partition by name)', false],
    ['count(*) filter (where id > 1) over ()', false],
    ['users.*, (select count(*) from posts where (posts.user_id = users.id)) as posts_count', false],
    ['coalesce((select sum(id) from posts), 0) as total', false],
    ['max(id, 2) as total', false],
    ['max(count(*), 2) as total', true],
    ['discount(name), count, coalesce(name, email)', false],
]);

test('it orders a table with a schema and a prefix', function () {
    DB::statement('create table pre_items (id integer primary key, name text, email text)');
    DB::table('pre_items')->insert(['id' => 1, 'name' => 'Same', 'email' => 'a@example.com']);
    DB::connection()->setTablePrefix('pre_');

    try {
        $query = DB::table('main.items')->orderBy('name');
        UniqueOrder::apply($query);

        expect($query->toSql())->toBe('select * from "main"."pre_items" order by "name" asc, "pre_items"."id" asc')
            ->and($query->get())->toHaveCount(1);
    } finally {
        DB::connection()->setTablePrefix('');
    }
});

test('it uses the model key when the table cannot be looked up', function () {
    $query = (new User)->setTable('other.dbo.users')->newQuery()->orderBy('name');
    UniqueOrder::apply($query);

    expect($query->toSql())->toEndWith('order by "name" asc, "other"."dbo"."users"."id" asc');
});

/**
 * Add an index that returns the rows with an equal name in another order after the first chunk.
 */
function changeOrderAfterFirstChunk(): void
{
    $indexed = false;
    DB::listen(function (QueryExecuted $query) use (&$indexed) {
        if (! $indexed && str_contains($query->sql, 'limit 5')) {
            $indexed = true;
            DB::statement('create index users_name_id on users (name, id desc)');
        }
    });
}

function sqlServerConnection(SchemaBuilder $schema): SqlServerConnection
{
    return new class($schema) extends SqlServerConnection
    {
        public function __construct(private readonly SchemaBuilder $schema)
        {
            parent::__construct(fn () => null);
        }

        #[Override]
        public function getSchemaBuilder(): SchemaBuilder
        {
            return $this->schema;
        }
    };
}

function joinPosts(Connection $connection): QueryBuilder
{
    return $connection->table('users')->join('posts', 'posts.user_id', '=', 'users.id');
}

function compositeKeyUser(): User
{
    return new class extends User
    {
        protected $table = 'users';

        protected $primaryKey = ['id', 'name'];

        public $incrementing = false;
    };
}

function orderByName(int $column = 1, string $direction = 'asc'): array
{
    return [
        'columns' => array_map(fn (string $name) => [
            'data' => $name,
            'name' => $name,
            'searchable' => 'true',
            'orderable' => 'true',
            'search' => ['value' => '', 'regex' => 'false'],
        ], ['id', 'name', 'email']),
        'order' => [['column' => $column, 'dir' => $direction]],
    ];
}

/**
 * @return array<int, array<int, string>>
 */
function exportUniqueOrder(Closure $source, ?string $uniqueColumn, array $request): array
{
    UniqueOrderDataTable::$source = $source;
    UniqueOrderDataTable::$uniqueColumn = $uniqueColumn;

    $job = new DataTableExportJob([UniqueOrderDataTable::class, []], ['export_type' => 'csv', ...$request], null);
    $job->withBatchId('unique-order');
    $job->handle();

    $lines = explode("\n", trim((string) Storage::disk('local')->get('unique-order.csv')));

    return array_map(fn (string $line) => str_getcsv($line, escape: ''), array_slice($lines, 1));
}

class UniqueOrderDataTable extends DataTable
{
    use WithExportQueue;

    public static ?Closure $source = null;

    public static ?string $uniqueColumn = null;

    public function dataTable(Builder $query): QueryDataTable
    {
        return EloquentDataTable::canCreate($query) ? new EloquentDataTable($query) : new QueryDataTable($query);
    }

    public function query(): Builder
    {
        return (self::$source)();
    }

    public function exportUniqueColumn(): ?string
    {
        return self::$uniqueColumn;
    }

    #[Override]
    public function html(): Yajra\DataTables\Html\Builder
    {
        return parent::html()->columns([Column::make('id'), Column::make('name'), Column::make('email')]);
    }
}
