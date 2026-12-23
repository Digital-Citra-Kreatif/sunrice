<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Events\TransactionCommitting;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Sunrice\Admin\Actions\Permissions\SyncPermissions;
use Sunrice\Admin\Activity\Activity;
use Sunrice\Admin\Activity\ActivityLog;
use Sunrice\Admin\Ai\AiToken;
use Sunrice\Admin\Events\ActivityRecorded;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Resources\EditVersion;
use Sunrice\Admin\Resources\Forms\Form;
use Sunrice\Admin\Resources\Forms\TextInput;
use Sunrice\Admin\Resources\Resource;
use Sunrice\Admin\Resources\Tables\Action;
use Sunrice\Admin\Resources\Tables\Table;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;
use function Pest\Laravel\put;
use function Pest\Laravel\withHeaders;

/*
 * What a resource writes when the database undoes it for a deadlock: once
 * more from the start, for a resource that asks for it, with everything
 * that isn't in the database happening once. The deadlocks are made up,
 * and real ones on MySQL. Seats are on a connection of their own, as the
 * tests' transaction around the default one leaves no other try.
 */

final class Seat extends Model
{
    use SoftDeletes;

    public $timestamps = false;

    protected $connection = 'seats';

    protected $guarded = [];
}

/** As outside the tests: their transaction around the default connection doesn't count. (Laravel's own for tests looks at no other connection.) */
final class TransactionsUnderTheTests extends DatabaseTransactionsManager
{
    public function begin($connection, $level): void
    {
        parent::begin($connection, $level - $this->around($connection));
    }

    public function commit($connection, $levelBeingCommitted, $newTransactionLevel)
    {
        return parent::commit($connection, $levelBeingCommitted - $this->around($connection), $newTransactionLevel - $this->around($connection));
    }

    public function rollback($connection, $newTransactionLevel): void
    {
        $level = $newTransactionLevel - $this->around($connection);
        if ($level >= 0) { // Not the tests' own, at the end.
            parent::rollback($connection, $level);
        }
    }

    private function around(string $connection): int
    {
        return $connection === config('database.default') ? 1 : 0;
    }
}

final class SeatClaimed implements ShouldDispatchAfterCommit
{
    public function __construct(public string $name) {}
}

final class SeatResource extends Resource
{
    protected static string $model = Seat::class;

    public static int $attempts = 3;

    public static function writeAttempts(): int
    {
        return self::$attempts;
    }

    public static function can(Authorizable $user, string $ability, ?Model $record = null): bool
    {
        return true;
    }

    public static function form(Form $form): Form
    {
        return $form->schema([TextInput::make('name')->required()]);
    }

    public static function table(Table $table): Table
    {
        return $table->actions([
            Action::make('paint')->handle(fn (Seat $seat): string => tap('Painted.', fn () => $seat->update(['name' => $seat->name.'!']))),
            Action::bulk('paint-all')->handle(fn (Collection $seats): string => tap('All painted.', fn () => $seats->each(fn (Seat $seat) => $seat->update(['name' => $seat->name.'!'])))),
        ]);
    }
}

beforeEach(function () {
    $this->transactions = new TransactionsUnderTheTests;
    app()->instance('db.transactions', $this->transactions);
    DB::connection()->setTransactionManager($this->transactions);
    seatsOn(['driver' => 'sqlite', 'database' => ':memory:']);
    SeatResource::$attempts = 3;
    usePanel(fn (Panel $panel) => $panel->resources(SeatResource::class));
    app(SyncPermissions::class)->handle();
    $this->user = adminUser()->assignRole('super-admin');
    [, $this->token] = AiToken::issue((string) $this->user->id, 'Claude');
    actingAs($this->user);

    // What a resource's hooks do, each time, and what they leave until it's saved.
    $this->did = (object) ['tries' => 0, 'mails' => [], 'events' => [], 'recorded' => []];
    $hook = function (Seat $seat): void {
        $this->did->tries++;
        DB::afterCommit(fn () => $this->did->mails[] = $seat->name);
        event(new SeatClaimed($seat->name));
        app(ActivityLog::class)->record('claimed', 'claims', $seat, $seat->name);
    };
    foreach (['saved', 'deleted', 'restored', 'forceDeleted'] as $event) {
        Event::listen("eloquent.{$event}: ".Seat::class, $hook);
    }
    Event::listen(SeatClaimed::class, fn (SeatClaimed $event) => $this->did->events[] = $event->name);
    Event::listen(ActivityRecorded::class, fn (ActivityRecorded $event) => $this->did->recorded[] = $event->activity->action);
});

afterEach(function () {
    Schema::connection('seats')->dropIfExists('seats');
    DB::purge('seats');
});

function seatsOn(array $config): void
{
    DB::purge('seats');
    config(['database.connections.seats' => $config]);
    DB::connection('seats')->setTransactionManager(test()->transactions);
    Schema::connection('seats')->dropIfExists('seats');
    Schema::connection('seats')->create('seats', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->unsignedInteger('room')->default(1)->index();
        $table->softDeletes();
    });
}

/** The next writes of a seat end in a deadlock, after the row is written. */
function deadlocks(int $times): void
{
    foreach (['saved', 'deleted', 'restored', 'forceDeleted'] as $event) {
        Event::listen("eloquent.{$event}: ".Seat::class, function () use (&$times): void {
            if ($times-- > 0) {
                throw aDeadlock();
            }
        });
    }
}

function aDeadlock(): QueryException
{
    return new QueryException('seats', 'insert into seats', [], new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction', 40001));
}

function seats(): array
{
    return DB::connection('seats')->table('seats')->orderBy('id')->get()->map(fn (stdClass $seat): string => $seat->name.($seat->deleted_at === null ? '' : ' (trash)'))->all();
}

function seatTool(string $tool, array $arguments): string
{
    return (string) postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => ['resource' => 'seats', ...$arguments]]], ['Authorization' => 'Bearer '.test()->token])->json('result.content.0.text');
}

dataset('ways to write', [
    'creating' => [fn () => post('/admin/seats', ['name' => 'New'])->assertSessionHas('success'), ['A', 'B', 'T (trash)', 'New'], ['created']],
    'saving' => [fn () => put('/admin/seats/1', ['name' => 'A2'])->assertSessionHas('success'), ['A2', 'B', 'T (trash)'], ['updated']],
    'saving from the editor' => [function () {
        $version = get('/admin/seats/1/edit')->viewData('page')['props']['editVersion'];
        withHeaders([EditVersion::HEADER => $version])->put('/admin/seats/1', ['name' => 'A2'])->assertSessionHas('success');
    }, ['A2', 'B', 'T (trash)'], ['updated']],
    'deleting' => [fn () => delete('/admin/seats/1')->assertSessionHas('success'), ['A (trash)', 'B', 'T (trash)'], ['deleted']],
    'an action' => [fn () => post('/admin/seats/1/actions/paint')->assertSessionHas('success', 'Painted.'), ['A!', 'B', 'T (trash)'], ['paint']],
    'an action on several' => [fn () => post('/admin/seats/bulk', ['ids' => [1, 2], 'action' => 'paint-all'])->assertSessionHas('success', 'All painted.'), ['A!', 'B!', 'T (trash)'], ['paint-all', 'paint-all']],
    'deleting several' => [fn () => post('/admin/seats/bulk', ['ids' => [1, 2], 'action' => 'delete'])->assertSessionHas('success', '2 deleted.'), ['A (trash)', 'B (trash)', 'T (trash)'], ['deleted', 'deleted']],
    'restoring' => [fn () => post('/admin/seats/3/restore')->assertSessionHas('success'), ['A', 'B', 'T'], ['restored']],
    'restoring several' => [fn () => post('/admin/seats/bulk', ['ids' => [3], 'action' => 'restore'])->assertSessionHas('success'), ['A', 'B', 'T'], ['restored']],
    'deleting for good' => [fn () => delete('/admin/seats/3/force')->assertSessionHas('success'), ['A', 'B'], ['permanently deleted']],
    'an AI agent creating' => [fn () => expect(seatTool('save_record', ['values' => ['name' => 'New']]))->toContain('"saved":true'), ['A', 'B', 'T (trash)', 'New'], ['created']],
    'an AI agent saving' => [fn () => expect(seatTool('save_record', ['id' => '1', 'values' => ['name' => 'A2']]))->toContain('"saved":true'), ['A2', 'B', 'T (trash)'], ['updated']],
    'an AI agent deleting' => [fn () => expect(seatTool('delete_record', ['id' => '1']))->toContain('"trashed":true'), ['A (trash)', 'B', 'T (trash)'], ['deleted']],
    'an AI agent\'s action' => [fn () => expect(seatTool('run_action', ['ids' => ['1', '2'], 'action' => 'paint']))->toContain('"done":2'), ['A!', 'B!', 'T (trash)'], ['paint', 'paint']],
]);

/** Three seats, the last in the trash, that nobody was told of. */
function threeSeats(): void
{
    DB::connection('seats')->table('seats')->insert([['id' => 1, 'name' => 'A', 'deleted_at' => null], ['id' => 2, 'name' => 'B', 'deleted_at' => null], ['id' => 3, 'name' => 'T', 'deleted_at' => now()]]);
}

it('writes what an undone try didn\'t, once', function (Closure $write, array $seats, array $lines, int $deadlocks) {
    threeSeats();
    deadlocks($deadlocks);
    $write->call($this);

    $claims = count($this->did->mails);
    expect(seats())->toBe($seats)
        ->and(Activity::query()->whereIn('subject_type', ['seats'])->orderBy('id')->pluck('action')->all())->toBe($lines)
        // Once for each hook of the try that was kept.
        ->and($claims)->toBeGreaterThan(0)->and($this->did->tries)->toBe($claims + $deadlocks)
        ->and($this->did->events)->toBe($this->did->mails)
        ->and(Activity::query()->where('subject_type', 'claims')->count())->toBe($claims)
        ->and(array_count_values($this->did->recorded)['claimed'])->toBe($claims);
})->with('ways to write')->with(['no deadlock' => 0, 'one' => 1, 'two' => 2]);

it('says so when no try is kept, and leaves nothing', function (Closure $write, array $seats, array $lines, int $attempts) {
    threeSeats();
    deadlocks(9);
    SeatResource::$attempts = $attempts;
    try {
        $write->call($this);
        $said = false;
    } catch (Throwable) {
        $said = true; // It isn't the answer of a write that worked.
    }

    expect($said)->toBeTrue()->and($this->did->tries)->toBe($attempts);
    if ($attempts > 1) {
        expect(seats())->toBe(['A', 'B', 'T (trash)'])
            ->and($this->did->mails)->toBe([])->and($this->did->events)->toBe([])->and($this->did->recorded)->toBe([])
            ->and(Activity::query()->whereIn('subject_type', ['seats', 'claims'])->count())->toBe(0);
    }
})->with('ways to write')->with(['a resource that asks for more tries' => 3, 'any other' => 1]);

it('starts each try from the record as it is then', function (bool $editor) {
    threeSeats();
    $version = get('/admin/seats/1/edit')->viewData('page')['props']['editVersion'];
    $changed = false;
    Event::listen('eloquent.saving: '.Seat::class, function () use (&$changed): void {
        if (! $changed) {
            $changed = true;
            throw aDeadlock();
        }
    });
    // Someone else's change, once this try is undone.
    Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event): void {
        if ($event->connectionName === 'seats' && $event->connection->transactionLevel() === 0) {
            DB::connection('seats')->table('seats')->where('id', 1)->update(['name' => 'Theirs']);
        }
    });
    $response = withHeaders($editor ? [EditVersion::HEADER => $version] : [])->put('/admin/seats/1', ['name' => 'Mine']);

    // The editor's save is refused as a stale one is; one without a version overwrites, as always.
    $editor ? $response->assertSessionHasErrors(EditVersion::HEADER) : $response->assertSessionHasNoErrors();
    expect(seats()[0])->toBe($editor ? 'Theirs' : 'Mine');
})->with(['from the editor' => true, 'without a version' => false]);

it('doesn\'t write again once it\'s in the database, whatever goes wrong after', function () {
    Event::listen('eloquent.saved: '.Seat::class, fn () => DB::afterCommit(fn () => throw aDeadlock()));

    post('/admin/seats', ['name' => 'New'])->assertServerError();
    expect(seats())->toBe(['New'])->and($this->did->tries)->toBe(1);
});

it('tries again when the commit itself is undone', function () {
    $commits = 0;
    Event::listen(TransactionCommitting::class, function (TransactionCommitting $event) use (&$commits): void {
        if ($event->connectionName === 'seats' && ++$commits === 1) {
            DB::connection('seats')->getPdo()->rollBack();
            throw aDeadlock();
        }
    });

    post('/admin/seats', ['name' => 'New'])->assertSessionHas('success');
    expect(seats())->toBe(['New'])->and($this->did->tries)->toBe(2)->and($this->did->mails)->toBe(['New'])->and($this->did->events)->toBe(['New'])
        ->and(Activity::query()->orderBy('id')->pluck('action')->all())->toBe(['claimed', 'created']);
});

it('leaves the trying to a transaction around it', function () {
    deadlocks(1);
    expect(fn () => DB::connection('seats')->transaction(fn () => $this->withoutExceptionHandling()->post('/admin/seats', ['name' => 'New'])))->toThrow(PDOException::class, 'Deadlock');
    expect(seats())->toBe([])->and($this->did->tries)->toBe(1);
});

it('gets through a real deadlock, and counts again what the other one took', function (bool $new, int $room) {
    $config = config('database.connections.mysql');
    seatsOn($config);
    $seats = fn () => DB::connection('seats')->table('seats');
    $seats()->insert(['name' => 'Here', 'room' => 2]);
    $seats()->insert(array_fill(0, 200, ['name' => 'Row', 'room' => 1]));
    $version = $new ? null : get('/admin/seats/1/edit')->viewData('page')['props']['editVersion'];

    // The room's seats are counted with a lock before one is taken, as two people at the same instant both do.
    Event::listen('eloquent.saving: '.Seat::class, function (Seat $seat) use ($room): void {
        $this->counted[] = Seat::query()->where('room', 7)->lockForUpdate()->count();
        if (last($this->counted) >= $room) {
            throw ValidationException::withMessages(['name' => 'The room is full.']);
        }
        $seat->setAttribute('room', 7);
        if (count($this->counted) === 1) {
            fwrite($this->pipes[0], "take\n");
            usleep(700_000); // It waits for this one's lock now; what follows would wait for its.
        }
    });
    // Someone else, who has changed more, so it's this one the database undoes.
    $other = proc_open([PHP_BINARY, '-r', <<<'PHP'
        [, $dsn, $user, $password] = $argv;
        $db = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->beginTransaction();
        $db->exec("update seats set name = 'Changed' where id between 2 and 150");
        $db->query('select count(*) from seats where room = 7 for update')->fetchAll();
        echo "counted\n";
        fgets(STDIN);
        $db->exec("insert into seats (name, room) values ('Theirs', 7)");
        $db->commit();
        echo "done\n";
        PHP, '--', "mysql:host={$config['host']};port={$config['port']};dbname={$config['database']}", (string) $config['username'], (string) $config['password']], [['pipe', 'r'], ['pipe', 'w']], $this->pipes);
    expect(fgets($this->pipes[1]))->toBe("counted\n");

    $response = $new ? post('/admin/seats', ['name' => 'Mine']) : withHeaders([EditVersion::HEADER => $version])->put('/admin/seats/1', ['name' => 'Mine']);
    expect(fgets($this->pipes[1]))->toBe("done\n")->and(proc_close($other))->toBe(0)
        ->and($this->counted)->toBe([0, 1]);
    $room > 1 ? $response->assertSessionHasNoErrors()->assertSessionHas('success') : $response->assertSessionHasErrors(['name' => 'The room is full.']);
    $mine = $room > 1 ? ['Mine'] : [];
    expect($seats()->where('room', 7)->orderBy('name')->pluck('name')->all())->toBe([...$mine, 'Theirs'])
        ->and($seats()->where('id', 1)->value('name'))->toBe($new || $room === 1 ? 'Here' : 'Mine')
        ->and($seats()->count())->toBe($new && $room > 1 ? 203 : 202)
        ->and($this->did->mails)->toBe($mine)->and($this->did->events)->toBe($mine)
        ->and(Activity::query()->where('subject_type', 'seats')->pluck('action')->all())->toBe($room > 1 ? [$new ? 'created' : 'updated'] : []);
})->with(['creating' => true, 'saving from the editor' => false])->with(['room for both' => 2, 'room for one' => 1])
    ->skip(fn (): bool => DB::connection()->getDriverName() !== 'mysql', 'MySQL finds the deadlock at once.');
