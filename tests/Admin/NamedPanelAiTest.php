<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Sunrice\Admin\Actions\Ai\CreateAiToken;
use Sunrice\Admin\Actions\Ai\RevokeAiTokens;
use Sunrice\Admin\Actions\Permissions\SyncPermissions;
use Sunrice\Admin\Activity\Activity;
use Sunrice\Admin\Ai\AiToken;
use Sunrice\Admin\Ai\PanelServer;
use Sunrice\Admin\Exceptions\PanelMisconfigured;
use Sunrice\Admin\Http\Middleware\AuthenticateAiToken;
use Sunrice\Admin\Mail\SecurityAlert;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Panels;
use Sunrice\Admin\Resources\Forms\Form;
use Sunrice\Admin\Resources\Resource;
use Sunrice\Admin\Resources\Tables\Table;
use Sunrice\Admin\Security\AccountGuard;
use Sunrice\Admin\Security\SecurityLog;
use Sunrice\Tests\Admin\Fixtures\CustomerPanelProvider;
use Sunrice\Tests\Admin\Fixtures\NotesReadTool;
use Sunrice\Tests\Admin\Fixtures\NotesWriteTool;
use Sunrice\Tests\Admin\Fixtures\ShopReadTool;
use Sunrice\Tests\Admin\Fixtures\Site;
use Sunrice\Tests\Admin\Fixtures\TestPlugin;
use Workbench\App\Models\User;

use function Illuminate\Support\defer;
use function Pest\Laravel\artisan;
use function Pest\Laravel\call;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;

/*
 * AI agents in a named panel: a token opens its own panel's endpoint and
 * nothing else, with that panel's tools alone, for as long as its owner
 * may be there. Every refusal reads the same.
 */

require_once __DIR__.'/namedPanelHelpers.php';

/** @param  (Closure(Panel): Panel)|null  $more */
function usePanelsWithAi(?Closure $more = null): void
{
    useCustomerPanel(function (Panel $panel) use ($more): Panel {
        $panel->brand('Notes')->aiAccess()->tools(NotesReadTool::class, NotesWriteTool::class)->aiInstructions('A note is one line.');

        return $more === null ? $panel : $more($panel);
    }, staff: fn (Panel $panel): Panel => $panel->brand('Back office')->tools(ShopReadTool::class)->aiInstructions('The shop sells kettles.'));
    app(SyncPermissions::class)->handle();
}

/** Someone who may do everything everywhere, so that only the token's panel can refuse them. */
function aCustomerOfTheStaff(string $name = 'Budi'): User
{
    return aCustomer($name)->assignRole(Role::findOrCreate(SyncPermissions::superAdminRole(), 'web'));
}

function aTokenOf(string $panel, User $user, bool $readOnly = false): string
{
    return Panels::run($panel, fn (): string => AiToken::issue((string) $user->id, 'Claude', $readOnly)[1]);
}

/** One call of an agent, a request of its own; each from its own address, so no limit is shared unless asked. */
function agent(string $uri, ?string $token, string $method = 'tools/list', array $params = [], ?string $ip = null, string $verb = 'POST'): TestResponse
{
    static $calls = 0;
    $calls++;
    asANewRequest();

    return call($verb, $uri, [], [], [], array_filter([
        'REMOTE_ADDR' => $ip ?? '10.1.'.intdiv($calls, 250).'.'.($calls % 250 + 1),
        'HTTP_AUTHORIZATION' => $token === null ? null : "Bearer {$token}",
        'HTTP_ACCEPT' => 'application/json, text/event-stream',
        'CONTENT_TYPE' => 'application/json',
    ]), json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params]));
}

/** @return array{int, array<string, mixed>, string} all an answer says, but for the time */
function wholeAnswer(TestResponse $response): array
{
    return [$response->getStatusCode(), collect($response->headers->all())->except('date')->sortKeys()->all(), (string) $response->getContent()];
}

/** @return array<string, string> the address of every route a token opens => its panel */
function endpoints(): array
{
    $routes = array_filter(Route::getRoutes()->getRoutes(), fn (RoutingRoute $route): bool => in_array(AuthenticateAiToken::class, Route::gatherRouteMiddleware($route), true));

    return collect($routes)->mapWithKeys(fn (RoutingRoute $route): array => ['/'.$route->uri() => $route->getAction(Panels::ROUTE) ?? 'admin'])->all();
}

/** @return list<string> */
function namesOfTools(string $uri, string $token): array
{
    return array_column(agent($uri, $token)->assertOk()->json('result.tools'), 'name');
}

beforeEach(fn () => Mail::fake());

// Which token opens what --------------------------------------------------

it('opens each endpoint with a token of its own panel only', function () {
    usePanelsWithAi();
    $budi = aCustomerOfTheStaff();
    expect(endpoints())->toBe(['/mcp' => 'admin', '/mcp/upload' => 'admin', '/app/mcp' => 'customer']);

    foreach (endpoints() as $uri => $panel) {
        $unknown = wholeAnswer(agent($uri, 'sra_'.str_repeat('a', 40)));
        expect($unknown[0])->toBe(401);
        foreach (['admin', 'customer'] as $of) {
            foreach ([false, true] as $readOnly) {
                $answer = agent($uri, aTokenOf($of, $budi, $readOnly));
                $of === $panel ? expect($answer->getStatusCode())->not->toBe(401) : expect(wholeAnswer($answer))->toBe($unknown, "{$of} at {$uri}");
            }
        }
    }
});

it('refuses every token that no longer stands like an unknown one, for each of the panel\'s tools', function () {
    usePanelsWithAi();
    $of = fn (Closure $do, bool $verified = true): string => Panels::run('customer', fn (): string => $do(aCustomer('Person'.User::query()->count(), $verified)));
    $issue = fn (User $user, mixed ...$more): string => AiToken::issue((string) $user->id, 'Claude', ...$more)[1];
    $tokens = [
        'none' => null,
        'not a token' => 'secret',
        'a staff token' => aTokenOf('admin', aCustomerOfTheStaff()),
        'revoked' => $of(function (User $user) use ($issue): string {
            $plain = $issue($user);
            app(RevokeAiTokens::class)->one(AiToken::findValid($plain), $user);

            return $plain;
        }),
        'expired' => $of(fn (User $user): string => $issue($user, expiresAt: now()->subMinute())),
        'locked' => $of(function (User $user) use ($issue): string {
            $plain = $issue($user);
            app(AccountGuard::class)->lock($user);

            return $plain;
        }),
        'made while the account was being locked' => $of(function (User $user) use ($issue): string {
            app(AccountGuard::class)->lock($user);

            return $issue($user);
        }),
        'made just before signing out everywhere' => $of(function (User $user) use ($issue): string {
            $plain = $issue($user);
            AiToken::findValid($plain)->forceFill(['created_at' => now()->subMinute()])->save();
            $row = AiToken::findValid($plain)->getAttributes();
            app(AccountGuard::class)->signOutEverywhere($user);
            AiToken::query()->insert($row);

            return $plain;
        }),
        'not let in by access()' => $of($issue, verified: false),
        'of a deleted account' => $of(function (User $user) use ($issue): string {
            $plain = $issue($user);
            $user->newQuery()->whereKey($user->id)->delete();

            return $plain;
        }),
        'moved to another panel in the database' => $of(function (User $user) use ($issue): string {
            $plain = $issue($user);
            AiToken::query()->where('user_id', $user->id)->update(['panel' => 'admin']);

            return $plain;
        }),
    ];
    $tools = namesOfTools('/app/mcp', aTokenOf('customer', aCustomer('Rina')));
    expect($tools)->toBe(['notes_read', 'notes_rename']);

    $calls = [['initialize', []], ['tools/list', []], ['resources/list', []], ['prompts/list', []], ...array_map(fn (string $name): array => ['tools/call', ['name' => $name]], $tools)];
    $before = Activity::query()->count();
    foreach ($calls as [$method, $params]) {
        $unknown = wholeAnswer(agent('/app/mcp', 'sra_'.str_repeat('a', 40), $method, $params));
        expect($unknown[0])->toBe(401)->and($unknown[2])->not->toContain('admin');
        foreach ($tokens as $which => $token) {
            expect(wholeAnswer(agent('/app/mcp', $token, $method, $params)))->toBe($unknown, "{$which}, {$method}");
        }
    }
    expect(Activity::query()->count())->toBe($before)
        ->and(AiToken::query()->whereNotNull('last_used_at')->count())->toBe(1);
});

it('refuses the very next call once the person or the token is out', function (Closure $out) {
    usePanelsWithAi();
    $budi = aCustomer();
    $token = aTokenOf('customer', $budi);
    agent('/app/mcp', $token, 'tools/call', ['name' => 'notes_rename'])->assertOk()->assertJsonPath('result.isError', false);

    fromAnotherBrowser(fn () => $out($budi));

    agent('/app/mcp', $token, 'tools/call', ['name' => 'notes_rename'])->assertUnauthorized();
})->with([
    'access() says no' => [fn (User $user) => $user->forceFill(['email_verified_at' => null])->save()],
    'locked' => [fn (User $user) => app(AccountGuard::class)->lock($user)],
    'signed out everywhere' => [fn (User $user) => app(AccountGuard::class)->signOutEverywhere($user)],
    'tokens revoked' => [fn (User $user) => app(RevokeAiTokens::class)->all($user)],
]);

it('answers other methods the same with any token', function (string $verb) {
    usePanelsWithAi();
    $answers = array_map(fn (?string $token): array => wholeAnswer(agent('/app/mcp', $token, verb: $verb)), [null, aTokenOf('customer', aCustomer()), aTokenOf('admin', aCustomerOfTheStaff('Rina'))]);

    expect($answers[0][0])->toBe(405)->and($answers[1])->toBe($answers[0])->and($answers[2])->toBe($answers[0]);
})->with(['GET', 'DELETE']);

// What is there -----------------------------------------------------------

it('has the tools and words of its own panel and none of the staff\'s, also for a super admin', function () {
    usePanelsWithAi();
    $budi = aCustomerOfTheStaff();
    $token = aTokenOf('customer', $budi);
    $staffs = namesOfTools('/mcp', aTokenOf('admin', $budi));
    expect($staffs)->toContain('shop_read', 'run_command', 'read_error_log')
        ->and(count($staffs))->toBe(count(PanelServer::TOOLS) + 1);

    $hello = agent('/app/mcp', $token, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']])->assertOk();
    $said = $hello->getContent().agent('/app/mcp', $token)->getContent().agent('/app/mcp', $token, 'resources/list')->getContent().agent('/app/mcp', $token, 'prompts/list')->getContent();
    foreach ([...$staffs, 'kettles', 'Back office', 'artisan', '/mcp/upload'] as $theirs) {
        expect($said)->not->toContain($theirs);
    }
    expect($hello->json('result.serverInfo.name'))->toBe('Notes')
        ->and($hello->json('result.instructions'))->toContain('The panel is called Notes.', 'as the person who owns your access token', 'A note is one line.');

    $noSuch = fn (string $name): string => str_replace($name, '?', (string) agent('/app/mcp', $token, 'tools/call', ['name' => $name])->getContent());
    foreach ($staffs as $name) {
        expect($noSuch($name))->toBe($noSuch('made_up'));
    }

    expect(json_decode(agent('/app/mcp', $token, 'tools/call', ['name' => 'notes_read'])->json('result.content.0.text'), true))
        ->toBe(['panel' => 'customer', 'user' => 'Budi', 'staff' => false]);
});

it('lets a read-only token read and not write', function () {
    usePanelsWithAi();
    $token = aTokenOf('customer', aCustomer(), readOnly: true);

    expect(namesOfTools('/app/mcp', $token))->toBe(['notes_read']);
    agent('/app/mcp', $token, 'tools/call', ['name' => 'notes_read'])->assertJsonPath('result.isError', false);
    expect(agent('/app/mcp', $token, 'tools/call', ['name' => 'notes_rename'])->json('error.message'))->toContain('not found')
        ->and(Activity::query()->where('subject_type', 'notes')->count())->toBe(0);
});

it('is off until the panel asks for it, or while the config turns AI access off', function (Closure $configure, bool $enabled) {
    config(['sunrice-admin.ai.enabled' => $enabled]);
    useCustomerPanel($configure);
    $routes = array_filter(Route::getRoutes()->getRoutes(), fn (RoutingRoute $route): bool => preg_match('#^app/(mcp|ai)\b#', $route->uri()) === 1 || preg_match('/^sunrice\.customer\..*(ai|mcp)/', (string) $route->getName()) === 1);
    expect($routes)->toBe([]);

    customerSignsIn(aCustomer());
    get('/app')->assertInertia(fn (Assert $page) => $page->where('navigation', []));
    get('/app/ai')->assertNotFound();
    get('/app/mcp')->assertNotFound();
})->with([
    'not asked for' => [fn (Panel $panel) => $panel, true],
    'turned off in the config' => [fn (Panel $panel) => $panel->aiAccess()->tools(NotesReadTool::class), false],
]);

it('doesn\'t boot with what an agent couldn\'t use or shouldn\'t have', function (Closure $configure, string $says) {
    expect(fn () => useCustomerPanel($configure, staff: fn (Panel $panel): Panel => $panel->tools(ShopReadTool::class)))->toThrow(PanelMisconfigured::class, $says);
})->with([
    'tools without AI access' => [fn (Panel $p) => $p->tools(NotesReadTool::class), 'give it ->aiAccess()'],
    'instructions without AI access' => [fn (Panel $p) => $p->aiInstructions('Hello'), 'give it ->aiAccess()'],
    'one of the staff\'s own tools' => [fn (Panel $p) => $p->aiAccess()->tools(PanelServer::TOOLS[0]), 'it\'s the default panel\'s'],
    'a tool the app gave the staff' => [fn (Panel $p) => $p->aiAccess()->tools(ShopReadTool::class), 'it\'s the default panel\'s'],
    'a plugin that turns it on' => [fn (Panel $p) => $p->plugin(new TestPlugin('shop', register: fn (Panel $panel) => $panel->aiAccess())), 'that\'s for the app\'s panel provider'],
    'a resource at the endpoint\'s address' => [fn (Panel $p) => $p->resources(ResourceCalledMcp::class), 'not one of the panel\'s own paths'],
]);

final class ResourceCalledMcp extends Resource
{
    public static function key(): string
    {
        return 'mcp';
    }

    public static function model(): string
    {
        return Site::class;
    }

    public static function form(Form $form): Form
    {
        return $form;
    }

    public static function table(Table $table): Table
    {
        return $table;
    }
}

it('counts a person\'s calls in each panel, and refusals for the address', function () {
    config(['sunrice-admin.ai.requests_per_minute' => 2, 'sunrice-admin.ai.preauth_requests_per_minute' => 3]);
    usePanelsWithAi();
    $budi = aCustomerOfTheStaff();
    [$one, $two, $rinas, $staff] = [aTokenOf('customer', $budi), aTokenOf('customer', $budi), aTokenOf('customer', aCustomer('Rina')), aTokenOf('admin', $budi)];
    $call = fn (string $uri, string $token): int => agent($uri, $token, ip: '203.0.113.5')->getStatusCode();

    // One person's tokens share the limit, another person has their own.
    expect([$call('/app/mcp', $one), $call('/app/mcp', $two), $call('/app/mcp', $one), $call('/app/mcp', $two)])->toBe([200, 200, 429, 429])
        ->and([$call('/app/mcp', $rinas), $call('/app/mcp', $rinas), $call('/app/mcp', $rinas)])->toBe([200, 200, 429]);
    // Guessing: the address is stopped here, and still works at the staff's.
    expect(array_map(fn () => $call('/app/mcp', 'sra_'.str_repeat('b', 40)), range(1, 4)))->toBe([401, 401, 401, 429])
        ->and([$call('/mcp', $staff), $call('/mcp', $staff), $call('/mcp', $staff)])->toBe([200, 200, 429]);
});

it('counts one person apart in two named panels', function () {
    config(['sunrice-admin.ai.requests_per_minute' => 1, 'auth.guards.partner' => ['driver' => 'session', 'provider' => 'users']]);
    usePanelsWithAi();
    CustomerPanelProvider::$configure = fn (Panel $panel): Panel => CustomerPanelProvider::complete($panel)->path('partners')->guard('partner')->aiAccess();
    bootProviders(CustomerPanelProvider::as('partner'));
    $budi = aCustomer();
    $calls = fn (string $uri, string $panel): array => array_map(fn (): int => agent($uri, aTokenOf($panel, $budi))->getStatusCode(), [1, 2]);

    expect($calls('/app/mcp', 'customer'))->toBe([200, 429])->and($calls('/partners/mcp', 'partner'))->toBe([200, 429]);
});

it('counts the staff\'s calls for each token', function () {
    config(['sunrice-admin.ai.requests_per_minute' => 1]);
    usePanelsWithAi();
    $budi = aCustomerOfTheStaff();
    [$one, $two] = [aTokenOf('admin', $budi), aTokenOf('admin', $budi)];

    expect(array_map(fn (string $token): int => agent('/mcp', $token)->getStatusCode(), [$one, $two, $one, $two]))->toBe([200, 200, 429, 429]);
});

it('lets a person make ten tokens a minute', function () {
    usePanelsWithAi();
    $make = function (User $user, int $times): void {
        customerSignsIn($user);
        foreach (range(1, $times) as $i) {
            post('/app/ai/tokens', ['name' => "Laptop {$i}"]);
            asANewRequest();
        }
    };
    $make($budi = aCustomer(), 11);
    expect(session('errors')->first('name'))->toBe('Too many new tokens. Try again in a minute.')
        ->and(AiToken::query()->where('user_id', $budi->id)->count())->toBe(10)
        ->and(Activity::query()->where('action', 'token created')->count())->toBe(10);

    $make($rina = aCustomer('Rina'), 1);
    expect(AiToken::query()->where('user_id', $rina->id)->count())->toBe(1);
});

it('emails the staff about their own tokens and not about a named panel\'s, which are only in the activity log', function () {
    usePanelsWithAi();
    $rina = aCustomerOfTheStaff('Rina');
    $alerts = function (string $panel, string $uri) use ($rina): array {
        [, $plain] = Panels::run($panel, fn (): array => app(CreateAiToken::class)->handle($rina, 'Laptop'));
        defer()->invoke();
        agent($uri, $plain, ip: '203.0.113.5')->assertOk();
        agent($uri, $plain, ip: '203.0.113.6')->assertOk();
        defer()->invoke();

        return Mail::queued(SecurityAlert::class)->map(fn (SecurityAlert $mail): string => $mail->headline)->all();
    };

    expect($alerts('customer', '/app/mcp'))->toBe([])
        ->and(Activity::query()->where('via', 'customer')->orderBy('id')->pluck('action')->all())->toBe(['token created', 'token used from new IP'])
        ->and($alerts('admin', '/mcp'))->toBe(['A new AI access token was created', 'An AI access token was used from a new address']);

    // The other alerts are for a named panel too.
    Panels::run('customer', fn () => app(SecurityLog::class)->record('upload blocked', $rina, null, ['note' => 'shell.php']));
    defer()->invoke();
    expect(Mail::queued(SecurityAlert::class)->last()->headline)->toBe('A dangerous upload was blocked');
});

// The page ----------------------------------------------------------------

it('lists, makes and revokes only the person\'s own tokens of this panel', function () {
    usePanelsWithAi();
    $budi = aCustomerOfTheStaff();
    aTokenOf('admin', $budi);
    aTokenOf('customer', aCustomer('Rina'));
    [$staffs, $rinas] = AiToken::query()->orderBy('id')->pluck('id')->all();
    get('/app/ai')->assertRedirect('/sign-in');
    customerSignsIn($budi);

    get('/app')->assertInertia(fn (Assert $page) => $page->where('navigation.0.items.0.key', 'ai')->where('navigation.0.items.0.url', 'ai')->has('navigation', 1)->has('navigation.0.items', 1));
    get('/app/ai')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Ai/Index', false)
        ->where('endpoint', url('/app/mcp'))->where('tokens', [])->where('created', null)->missing('risks'));

    post('/app/ai/tokens', ['name' => '', 'expires_in_days' => 7])->assertSessionHasErrors(['name', 'expires_in_days']);
    post('/app/ai/tokens', ['name' => 'My laptop', 'read_only' => true, 'panel' => 'admin'])->assertRedirect();
    $token = AiToken::query()->where('name', 'My laptop')->sole();
    expect($token)->panel->toBe('customer')->user_id->toBe((string) $budi->id)->read_only->toBeTrue()
        ->and($token->expires_at?->isSameDay(now()->addDays(90)))->toBeTrue();

    $page = get('/app/ai')->assertInertia(fn (Assert $page) => $page->has('tokens', 1)->where('tokens.0.name', 'My laptop'));
    $plain = $page->inertiaProps('created.token');
    get('/app/ai')->assertInertia(fn (Assert $page) => $page->where('created', null)); // shown once
    expect(namesOfTools('/app/mcp', $plain))->toBe(['notes_read']);
    asANewRequest();

    foreach ([$staffs, $rinas, 999999] as $another) {
        delete("/app/ai/tokens/{$another}")->assertNotFound();
    }
    delete("/app/ai/tokens/{$token->id}")->assertRedirect();
    expect(AiToken::query()->orderBy('id')->pluck('id')->all())->toBe([$staffs, $rinas]);
    agent('/app/mcp', $plain)->assertUnauthorized();
});

it('doesn\'t show the staff\'s page a token of another panel', function () {
    usePanelsWithAi();
    $budi = aCustomerOfTheStaff();
    aTokenOf('customer', $budi);
    $id = AiToken::query()->sole()->id;
    $this->actingAs($budi, 'web');

    get('/admin/ai')->assertInertia(fn (Assert $page) => $page->where('tokens', [])->where('endpoint', url('/mcp')));
    delete("/admin/ai/tokens/{$id}")->assertNotFound();
    expect(AiToken::query()->count())->toBe(1);
});

it('keeps a new token for the page of its own panel', function () {
    usePanelsWithAi();
    $budi = aCustomerOfTheStaff();
    customerSignsIn($budi);
    post('/app/ai/tokens', ['name' => 'My laptop']);
    asANewRequest();
    $this->actingAs($budi, 'web');

    get('/admin/ai')->assertInertia(fn (Assert $page) => $page->where('created', null));
});

// What the staff see ------------------------------------------------------

it('tells the staff which panel a token and a change are of', function () {
    usePanelsWithAi();
    $admin = aCustomerOfTheStaff('Rina');
    $budi = aCustomer();
    [$token] = Panels::run('customer', fn (): array => app(CreateAiToken::class)->handle($budi, 'Laptop'));
    aTokenOf('admin', $budi);
    agent('/app/mcp', aTokenOf('customer', $budi), 'tools/call', ['name' => 'notes_rename'])->assertOk();
    $line = Activity::query()->where('subject_type', 'notes')->sole();
    expect($line)->source->toBe('ai')->via->toBe('Claude')->user_name->toBe('Budi')->and($line->panelId())->toBe('customer');

    asANewRequest();
    $this->actingAs($admin, 'web');
    get('/admin/activity?type=notes')->assertInertia(fn (Assert $page) => $page->where('rows.data.0.via', 'Claude')->where('rows.data.0.panel', 'Customer panel'));
    get("/admin/users/{$budi->id}/edit")->assertInertia(fn (Assert $page) => $page->where('aside.0.blocks', fn ($blocks) => str_contains((string) json_encode($blocks), 'Admin panel: 1, Customer panel: 2')
        && str_contains((string) json_encode($blocks, JSON_UNESCAPED_UNICODE), ' · Customer panel · IP')));
    artisan('sunrice:ai-token', ['email' => $budi->email, '--list' => true])->expectsTable(['ID', 'Name', 'Panel', 'Read-only', 'Expires', 'Last used', 'Created'], AiToken::query()->orderBy('id')->get()->map(fn (AiToken $t): array => [
        $t->id, $t->name, $t->panel, 'no', $t->expires_at?->toDateString() ?? 'never', $t->last_used_at?->diffForHumans() ?? 'never', $t->created_at?->toDateString(),
    ])->all());
    artisan('sunrice:ai-token', ['email' => $budi->email, '--revoke' => (string) $token->id])->assertSuccessful();
    expect(Activity::query()->where('action', 'token revoked')->sole()->properties['note'])->toBe('"Laptop", panel "customer"');

    post("/admin/users/{$budi->id}/actions/revoke-tokens")->assertRedirect();
    expect(AiToken::query()->count())->toBe(0)
        ->and(Activity::query()->where('action', 'tokens revoked')->sole()->properties['note'])->toBe('2 AI access tokens (admin: 1, customer: 1)');
});

it('ends the tokens of every panel with the account\'s sign-ins', function (string $how) {
    usePanelsWithAi();
    $budi = aCustomerOfTheStaff();
    $tokens = ['/mcp' => aTokenOf('admin', $budi), '/app/mcp' => aTokenOf('customer', $budi)];

    app(AccountGuard::class)->{$how}($budi);

    foreach ($tokens as $uri => $token) {
        agent($uri, $token)->assertUnauthorized();
    }
    expect(AiToken::query()->count())->toBe(0);
})->with(['signOutEverywhere', 'lock']);

// Tokens from before ------------------------------------------------------

/** The row and the token 0.8.23 made. */
function aTokenOf0823(User $user): string
{
    DB::table('sunrice_ai_tokens')->insert([
        'user_id' => (string) $user->id, 'name' => 'Claude on my laptop', 'token_hash' => 'fe48aa29dee9d313dd16abe27dd2e624fb39a9b3b1ed5a0f2674c4e908e25b4c', 'read_only' => 0,
        'expires_at' => null, 'last_used_at' => null, 'last_used_ip' => null, 'created_at' => '2026-12-23 21:49:42', 'updated_at' => '2026-12-23 21:49:42',
    ]);

    return 'sra_kE83mi6021ptx7e9X1lljAmkXg6AHy0Rwx5lCHAE';
}

it('keeps a token of 0.8.23 working in the staff\'s panel only, before and after the new column, and takes it back', function () {
    usePanelsWithAi();
    $budi = aCustomerOfTheStaff();
    $migration = require dirname(__DIR__, 2).'/packages/admin/database/migrations/2026_01_01_000015_add_panel_to_sunrice_ai_tokens_table.php';
    $migration->down();
    $old = aTokenOf0823($budi);
    $check = function () use ($old, $budi): void {
        expect(namesOfTools('/mcp', $old))->toContain('shop_read');
        agent('/app/mcp', $old)->assertUnauthorized();
        asANewRequest();
        $this->actingAs($budi, 'web');
        get('/admin/ai')->assertInertia(fn (Assert $page) => $page->has('tokens', AiToken::query()->get()->where('panel', 'admin')->count()));
        get("/admin/users/{$budi->id}/edit")->assertOk();
        expect(app(CreateAiToken::class)->handle($budi, 'Another')[0]->panel)->toBe('admin');
    };

    $check();
    expect(Schema::hasColumn('sunrice_ai_tokens', 'panel'))->toBeFalse();
    $migration->up();
    $check();
    expect(DB::table('sunrice_ai_tokens')->pluck('panel')->unique()->all())->toBe(['admin']);

    // Back: a customer's token doesn't become one of the staff's.
    aTokenOf('customer', $budi);
    $migration->down();
    expect(AiToken::query()->orderBy('id')->pluck('name')->all())->toBe(['Claude on my laptop', 'Another', 'Another']);
    $migration->up();
})->skip(fn (): bool => in_array(DB::getDriverName(), ['mysql', 'mariadb'], true), 'Changing a table commits the test\'s transaction there.');

it('makes no token the code before it would take for one of the staff\'s', function () {
    usePanelsWithAi();
    $plain = aTokenOf('customer', aCustomerOfTheStaff());

    expect(AiToken::query()->where('token_hash', hash('sha256', $plain))->exists())->toBeFalse();
});
