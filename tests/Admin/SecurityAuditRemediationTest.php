<?php

declare(strict_types=1);

use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\Proxy;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Sunrice\Admin\Actions\Media\UploadMedia;
use Sunrice\Admin\Actions\Permissions\SyncPermissions;
use Sunrice\Admin\Actions\Settings\SaveSettings;
use Sunrice\Admin\Actions\Settings\SendTestMail;
use Sunrice\Admin\Ai\AiToken;
use Sunrice\Admin\Ai\Tools\UploadMedia as AiUploadMedia;
use Sunrice\Admin\Auth\WeakPasswordAtLogin;
use Sunrice\Admin\Http\Middleware\HandleInertiaRequests;
use Sunrice\Admin\Media\Media;
use Sunrice\Admin\Media\SafeSvg;
use Sunrice\Admin\Notifications\LoginCode;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Preferences\Preferences;
use Sunrice\Admin\Resources\Forms\Form;
use Sunrice\Admin\Resources\Forms\TextInput;
use Sunrice\Admin\Resources\Resource;
use Sunrice\Admin\Resources\Tables\Action;
use Sunrice\Admin\Resources\Tables\ActionFailed;
use Sunrice\Admin\Resources\Tables\Column;
use Sunrice\Admin\Resources\Tables\Filter;
use Sunrice\Admin\Resources\Tables\Table;
use Sunrice\Admin\Security\AccountGuard;
use Sunrice\Admin\Security\SecurityLog;
use Sunrice\Admin\Security\SecuritySettings;
use Sunrice\Admin\Support\AppUrl;
use Sunrice\Admin\Support\PublicAddress;
use Sunrice\Tests\Admin\Fixtures\Note;
use Sunrice\Tests\Admin\Fixtures\Product;
use Sunrice\Tests\Admin\Fixtures\ProductResource;
use Sunrice\Tests\Admin\Fixtures\TestPlugin;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Workbench\App\Models\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\assertGuest;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;
use function Pest\Laravel\put;

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    config(['sunrice-admin.media.trash_disk' => 'local']);
});

it('CMS-005: blocks all SafeSvg denylist bypass classes via strict DOM allowlist while allowing clean SVGs', function () {
    $unsafe = [
        '<a href="data:application/xhtml+xml,%3Chtml/%3E"><rect width="1" height="1"/></a>',
        '<a href="data:application/xhtml+xml;base64,PGh0bWwvPg=="><rect width="1" height="1"/></a>',
        '<animate attributeName="href" values="x;data:image/svg+xml,foo"/>',
        '<x:meta xmlns:x="http://www.w3.org/1999/xhtml" http-equiv="refresh" content="0;url=https://example.invalid"/>',
        '<circle cx="5" cy="5" r="4"/><?php echo 1; ?>',
        '<circle cx="5" cy="5" r="4"/><?= 1 ?>',
        '<style>@\69mport url("https://example.invalid/a.css");</style>',
        '<style>rect{fill:url(https://example.invalid/a.svg#x)}</style>',
        '<rect style="fill:url(https://example.invalid/a.svg#x)" width="1" height="1"/>',
        '<use href="https://example.invalid/sprite.svg#icon"/>',
        '<use xlink:href="https://example.invalid/sprite.svg#icon"/>',
    ];

    foreach ($unsafe as $body) {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 10 10">'.$body.'</svg>';
        expect(SafeSvg::isSafe($svg))->toBeFalse($body);
    }

    expect(SafeSvg::isSafe('<?php echo 1; ?><svg xmlns="http://www.w3.org/2000/svg"/>'))->toBeFalse()
        ->and(SafeSvg::isSafe('<?xml version="1.0" encoding="UTF-8"?><?xml-stylesheet href="https://example.invalid/x.xsl"?><svg xmlns="http://www.w3.org/2000/svg"/>'))->toBeFalse()
        ->and(SafeSvg::isSafe('<svg xmlns="http://www.w3.org/2000/svg"><!-- <?php echo 1; ?> --><rect width="1" height="1"/></svg>'))->toBeFalse();

    $safe = '<?xml version="1.0" encoding="UTF-8"?>'
        .'<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 24 24">'
        .'<defs><linearGradient id="grad"><stop offset="0%" stop-color="#f80"/></linearGradient><circle id="dot" cx="12" cy="12" r="4"/></defs>'
        .'<style>.icon{fill:url(#grad);}</style>'
        .'<use xlink:href="#dot"/>'
        .'<a href="#top"><rect class="icon" width="10" height="10"/></a>'
        .'<a href="https://example.com"><path d="M0 0h10v10H0z"/></a>'
        .'</svg>';
    expect(SafeSvg::isSafe($safe))->toBeTrue();

    $phpSvg = UploadedFile::fake()->createWithContent('evil.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><text><?php echo 1; ?></text></svg>');
    expect(fn () => app(UploadMedia::class)->handle($phpSvg))->toThrow(ValidationException::class);

    $cleanUpload = UploadedFile::fake()->createWithContent('clean.svg', $safe);
    expect(app(UploadMedia::class)->handle($cleanUpload)->mime_type)->toBe('image/svg+xml');
});

function mcpTool(string $token, string $name, array $arguments = []): array|string
{
    $response = postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => $name, 'arguments' => $arguments],
    ], ['Authorization' => "Bearer {$token}"])->assertOk();

    $text = (string) ($response->json('result.content.0.text') ?? $response->json('error.message') ?? '');
    $decoded = json_decode($text, true);

    return is_array($decoded) ? $decoded : $text;
}

it('CMS-008: gates read_docs behind sunrice.docs.view and enforces policy/resource rules in delete_record', function () {
    Product::createTables();
    usePanel(fn (Panel $panel) => $panel->plugin(new TestPlugin('shop', register: fn (Panel $p) => $p->resources(ProductResource::class))));
    app(SyncPermissions::class)->handle();

    $product = Product::query()->create(['name' => 'Teapot', 'sku' => 'TP-1', 'price' => 42, 'status' => 'draft']);

    $noDocs = adminUser(Panel::ACCESS, 'sunrice.ai.connect', 'shop.products.delete', 'sunrice.users.delete');
    [, $token] = AiToken::issue((string) $noDocs->id, 'Agent');

    expect(mcpTool($token, 'read_docs'))->toContain('permission')
        // ProductPolicy::delete() returns false even with shop.products.delete Spatie permission.
        ->and(mcpTool($token, 'delete_record', ['resource' => 'products', 'id' => (string) $product->id]))->not->toBeArray()
        ->and(Product::query()->find($product->id))->not->toBeNull()
        // UserResource::deleteRecord() refuses self-deletion even via AI.
        ->and(mcpTool($token, 'delete_record', ['resource' => 'users', 'id' => (string) $noDocs->id]))->not->toBeArray()
        ->and(User::query()->find($noDocs->id))->not->toBeNull();

    $noDocs->givePermissionTo('sunrice.docs.view');
    expect(mcpTool($token, 'read_docs'))->toHaveKey('sections');
});

it('CMS-011: hides current_password for peer admins on edit form and excludes unrecorded secrets from AI tools', function () {
    usePanel();
    app(SyncPermissions::class)->handle();

    $target = adminUser(Panel::ACCESS);
    $super = adminUser()->assignRole(SyncPermissions::superAdminRole());

    actingAs($super);
    get("/admin/users/{$target->id}/edit")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->missing('values.current_password')
        ->where('sections', fn ($sections): bool => ! collect($sections)
            ->flatMap(fn ($section) => $section['fields'] ?? [])
            ->pluck('name')
            ->contains('current_password')));

    $aiAdmin = adminUser(Panel::ACCESS, 'sunrice.ai.connect', 'sunrice.users.view', 'sunrice.users.update');
    [, $token] = AiToken::issue((string) $aiAdmin->id, 'AdminBot');

    $fetchedSelf = mcpTool($token, 'get_record', ['resource' => 'users', 'id' => (string) $aiAdmin->id]);
    expect($fetchedSelf)->toHaveKey('values')
        ->and($fetchedSelf['values'])->not->toHaveKey('current_password')
        ->and(array_column($fetchedSelf['fields'] ?? [], 'name'))->not->toContain('current_password');

    $saveSelfResult = mcpTool($token, 'save_record', [
        'resource' => 'users',
        'id' => (string) $aiAdmin->id,
        'values' => ['name' => 'Updated', 'current_password' => 'anything'],
    ]);
    expect($saveSelfResult)->toBeString();
});

it('CMS-009: blocks private IPv6 literals/addresses, non-80/443 media URLs, and oversized streaming responses', function () {
    usePanel();

    expect(PublicAddress::isPublic('::1'))->toBeFalse()
        ->and(PublicAddress::isPublic('fc00::1'))->toBeFalse()
        ->and(PublicAddress::isPublic('fe80::1'))->toBeFalse()
        ->and(PublicAddress::isPublic('::ffff:127.0.0.1'))->toBeFalse()
        ->and(PublicAddress::isPublic('::ffff:10.0.0.1'))->toBeFalse()
        ->and(PublicAddress::isPublic('2001:4860:4860::8888'))->toBeTrue()
        ->and(PublicAddress::of('::1'))->toBeNull()
        ->and(PublicAddress::of('[fc00::1]'))->toBeNull()
        ->and(PublicAddress::of('2001:4860:4860::8888'))->toBe('2001:4860:4860::8888');

    $user = adminUser(Panel::ACCESS, 'sunrice.ai.connect', 'sunrice.media.upload');
    [, $token] = AiToken::issue((string) $user->id, 'MediaBot');

    expect(mcpTool($token, 'upload_media', ['url' => 'https://93.184.216.34:8443/logo.png']))->toContain('port')
        ->and(mcpTool($token, 'upload_media', ['url' => 'http://93.184.216.34:8080/logo.png']))->toContain('port')
        ->and(mcpTool($token, 'upload_media', ['url' => 'http://[fc00::1]/logo.png']))->not->toBeArray();

    config(['sunrice-admin.media.max_upload_kb' => 1]);
    $v4 = AiUploadMedia::downloadOptions('cdn.example.com', 443, '93.184.216.34', 1024);
    $v6 = AiUploadMedia::downloadOptions('cdn.example.com', 443, '2001:4860:4860::8888', 1024);

    expect(array_key_exists('stream', $v4))->toBeFalse()
        ->and($v4['allow_redirects'])->toBeFalse()
        ->and($v4['decode_content'])->toBeFalse()
        ->and($v4['force_ip_resolve'])->toBe('v4')
        ->and($v6['force_ip_resolve'])->toBe('v6')
        ->and($v4['curl'][CURLOPT_RESOLVE] ?? null)->toBe(['cdn.example.com:443:93.184.216.34'])
        ->and($v6['curl'][CURLOPT_RESOLVE] ?? null)->toBe(['cdn.example.com:443:[2001:4860:4860::8888]']);

    $usedHandler = [];
    $proxy = Proxy::wrapStreaming(
        function ($request, array $options) use (&$usedHandler) {
            $usedHandler[] = 'curl';

            return Create::promiseFor(new GuzzleResponse(200));
        },
        function ($request, array $options) use (&$usedHandler) {
            $usedHandler[] = 'stream';

            return Create::promiseFor(new GuzzleResponse(200));
        },
    );
    $proxy(new GuzzleRequest('GET', 'https://cdn.example.com/logo.png'), $v4);
    $proxy(new GuzzleRequest('GET', 'https://cdn.example.com/logo.png'), $v6);
    expect($usedHandler)->toBe(['curl', 'curl']);

    $curlFactory = new CurlFactory(1);
    foreach ([$v4, $v6] as $opts) {
        $easy = $curlFactory->create(new GuzzleRequest('GET', 'https://cdn.example.com/logo.png'), $opts);
        expect($easy->handle)->toBeInstanceOf(CurlHandle::class);
        $curlFactory->release($easy);
    }

    $v4['on_headers'](new GuzzleResponse(200, ['Content-Length' => '1024']));
    expect(fn () => $v4['on_headers'](new GuzzleResponse(200, ['Content-Length' => '1025'])))->toThrow(RuntimeException::class);
    $v4['progress'](1024, 1024);
    expect(fn () => $v4['progress'](0, 1025))->toThrow(RuntimeException::class);

    Http::fake([
        'https://93.184.216.34/big.png' => Http::response(str_repeat('A', 32768), 200, ['Content-Type' => 'image/png']),
    ]);

    expect(mcpTool($token, 'upload_media', ['url' => 'https://93.184.216.34/big.png']))->toContain('larger than');
});

it('CMS-010: requires delete permission for trashed resources, exports, and media endpoints', function () {
    $exportableNotes = new class extends Resource
    {
        protected static string $model = Note::class;

        public static function key(): string
        {
            return 'notes';
        }

        public static function label(): string
        {
            return 'Notes';
        }

        public static function singularLabel(): string
        {
            return 'Note';
        }

        public static function form(Form $form): Form
        {
            return $form->schema([TextInput::make('title')->required()]);
        }

        public static function table(Table $table): Table
        {
            return $table
                ->columns([Column::make('title')])
                ->filters([Filter::make('trashed')->options(['only' => 'Deleted'])->query(fn (Builder $query) => $query->onlyTrashed())])
                ->exportable();
        }
    };
    usePanel(fn (Panel $panel) => $panel->plugin(new TestPlugin('shop', register: fn (Panel $p) => $p->resources($exportableNotes::class))));
    app(SyncPermissions::class)->handle();

    Note::query()->create(['title' => 'Active Note']);
    $gone = Note::query()->create(['title' => 'Trashed Secret Note']);
    $gone->delete();

    $mediaLive = Media::query()->create(['title' => 'Live Photo', 'disk' => 'public', 'path' => 'live.png', 'filename' => 'live.png', 'mime_type' => 'image/png', 'size' => 10]);
    $mediaTrashed = Media::query()->create(['title' => 'Secret Trash Media', 'disk' => 'public', 'path' => 'secret.png', 'filename' => 'secret.png', 'mime_type' => 'image/png', 'size' => 10]);
    Storage::disk('public')->put($mediaTrashed->path, 'fixture bytes');
    $mediaTrashed->delete();

    $viewer = adminUser(Panel::ACCESS, 'shop.notes.view', 'shop.notes.export', 'sunrice.media.view');
    actingAs($viewer);

    get('/admin/shop/notes?filters[trashed]=only')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)->where('rows.data.0.title', 'Active Note'));
    get('/admin/shop/notes?status=trashed')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)->where('rows.data.0.title', 'Active Note'));
    expect(get('/admin/shop/notes/export?filters[trashed]=only')->assertOk()->streamedContent())
        ->not->toContain('Trashed Secret Note')
        ->toContain('Active Note');
    expect(get('/admin/shop/notes/export?status=trashed')->assertOk()->streamedContent())
        ->not->toContain('Trashed Secret Note')
        ->toContain('Active Note');

    get('/admin/media?status=trashed')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('media.data.0.title', 'Live Photo')->where('media.total', 1));
    expect(get('/admin/media/picker?status=trashed')->assertOk()->json('items.*.title'))->toBe(['Live Photo']);
    expect(get("/admin/media/picker?ids[]={$mediaTrashed->id}")->assertOk()->json('items'))->toBe([]);
    get("/admin/media/{$mediaTrashed->id}/usages")->assertNotFound();
    get("/admin/media/{$mediaLive->id}/usages")->assertOk();

    $deleter = adminUser(Panel::ACCESS, 'shop.notes.view', 'shop.notes.delete', 'shop.notes.export', 'sunrice.media.view', 'sunrice.media.delete');
    actingAs($deleter);

    get('/admin/shop/notes?filters[trashed]=only')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)->where('rows.data.0.title', 'Trashed Secret Note'));
    expect(get('/admin/shop/notes/export?filters[trashed]=only')->assertOk()->streamedContent())
        ->toContain('Trashed Secret Note');
    get('/admin/media?status=trashed')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('media.total', 1)->where('media.data.0.title', 'Secret Trash Media'));
    get("/admin/media/{$mediaTrashed->id}/usages")->assertOk();
});

it('CMS-011: revokes sessions and AI tokens on password reset/change and requires current_password on self-edit', function () {
    usePanel();
    $strong = 'Correct-Horse-Battery-99!';
    $next = 'Better-Strong-Passphrase-88!';
    $next2 = 'Third-Strong-Passphrase-77!';
    $guard = app(AccountGuard::class);
    $staleRequest = Request::create('/admin', 'GET');
    $staleRequest->setLaravelSession(app('session.store'));

    // 1) Password reset revokes prior sessions and AI tokens.
    $rina = adminUser(Panel::ACCESS, 'sunrice.users.view', 'sunrice.users.update');
    $rina->forceFill(['email' => 'rina@example.com', 'password' => $strong])->save();
    [, $resetToken] = AiToken::issue((string) $rina->id, 'CLI');

    $staleRequest->session()->put(AccountGuard::LOGIN_AT, now()->subMinute()->timestamp);
    expect($guard->sessionAllowed($staleRequest, $rina))->toBeTrue();

    $brokerToken = PasswordBroker::broker()->createToken($rina);
    post('/admin/reset-password', ['token' => $brokerToken, 'email' => 'rina@example.com', 'password' => $next, 'password_confirmation' => $next])
        ->assertRedirect('/admin/login')->assertSessionHasNoErrors();

    expect($guard->sessionAllowed($staleRequest, $rina->fresh()))->toBeFalse()
        ->and(AiToken::query()->where('user_id', (string) $rina->id)->count())->toBe(0);

    // 2) Self-edit via UserResource requires current_password for password or email changes.
    post('/admin/login', ['email' => 'rina@example.com', 'password' => $next])->assertRedirect('/admin');
    get("/admin/users/{$rina->id}/edit")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('values.current_password', null)
        ->where('sections', fn ($sections): bool => collect($sections)
            ->flatMap(fn ($section) => $section['fields'] ?? [])
            ->pluck('name')
            ->contains('current_password')));
    put("/admin/users/{$rina->id}", ['name' => 'Rina', 'email' => 'rina@example.com', 'password' => $next2, 'password_confirmation' => $next2, 'roles' => $rina->roles->pluck('name')->all()])
        ->assertSessionHasErrors('current_password');
    put("/admin/users/{$rina->id}", ['name' => 'Rina', 'email' => 'rina2@example.com', 'roles' => $rina->roles->pluck('name')->all()])
        ->assertSessionHasErrors('current_password');

    [, $selfToken] = AiToken::issue((string) $rina->id, 'SelfBot');
    put("/admin/users/{$rina->id}", ['name' => 'Rina', 'email' => 'rina@example.com', 'current_password' => $next, 'password' => $next2, 'password_confirmation' => $next2, 'roles' => $rina->roles->pluck('name')->all()])
        ->assertSessionHasNoErrors();

    expect(AiToken::query()->where('user_id', (string) $rina->id)->count())->toBe(0)
        ->and($selfToken)->not->toBe('');

    // 3) UpdateAccount and ChooseStrongerPassword both revoke sessions and AI tokens.
    [, $accToken] = AiToken::issue((string) $rina->id, 'AccBot');
    post('/admin/logout');
    post('/admin/login', ['email' => 'rina@example.com', 'password' => $next2])->assertRedirect('/admin');
    put('/admin/account', ['name' => 'Rina Updated', 'email' => 'rina@example.com', 'current_password' => $next2, 'password' => $strong, 'password_confirmation' => $strong])
        ->assertSessionHasNoErrors();
    expect(AiToken::query()->where('user_id', (string) $rina->id)->count())->toBe(0)
        ->and($accToken)->not->toBe('');

    // Simulate stronger-password prompt completion.
    $rina->forceFill(['password' => 'weakpass'])->save();
    post('/admin/logout');
    post('/admin/login', ['email' => 'rina@example.com', 'password' => 'weakpass'])->assertRedirect('/admin');
    [, $weakToken] = AiToken::issue((string) $rina->id, 'WeakBot');
    $before = now()->subSeconds(5)->timestamp;
    put('/admin/stronger-password', ['password' => $next, 'password_confirmation' => $next])->assertRedirect('/admin');

    $reqBefore = Request::create('/admin', 'GET');
    $reqBefore->setLaravelSession(app('session.store'));
    $reqBefore->session()->put(AccountGuard::LOGIN_AT, $before);
    expect(AiToken::query()->where('user_id', (string) $rina->id)->count())->toBe(0)
        ->and($guard->sessionAllowed($reqBefore, $rina->fresh()))->toBeFalse()
        ->and($weakToken)->not->toBe('');

    foreach ([$resetToken, $selfToken, $accToken, $weakToken] as $revoked) {
        postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => "Bearer {$revoked}"])->assertUnauthorized();
    }
});

it('CMS-012: falls back to DB on cache failures and fails closed with 503 if DB is unavailable', function () {
    usePanel();
    $guard = app(AccountGuard::class);
    $weak = app(WeakPasswordAtLogin::class);

    $user = adminUser(Panel::ACCESS);
    $user->forceFill(['password' => 'weakpass'])->save();
    $guard->lock($user, 'compromised');
    $loginReq = Request::create('/admin/login', 'POST');
    $loginReq->setLaravelSession(app('session.store'));
    $weak->check($loginReq, $user, 'weakpass', true);

    Cache::partialMock()->shouldReceive('get')->andThrow(new RuntimeException('Cache unavailable'));
    $freshGuard = new AccountGuard(app(SecurityLog::class));
    $freshWeak = new WeakPasswordAtLogin(app(SecurityLog::class));

    expect($freshGuard->isLocked($user))->toBeTrue()
        ->and($freshWeak->flagged($user))->toBeTrue();

    $failDb = true;
    DB::beforeExecuting(function (string $sql) use (&$failDb): void {
        if ($failDb && str_contains($sql, 'sunrice_account_security')) {
            throw new RuntimeException('DB unavailable');
        }
    });

    $freshGuard2 = new AccountGuard(app(SecurityLog::class));
    $freshWeak2 = new WeakPasswordAtLogin(app(SecurityLog::class));
    try {
        expect(fn () => $freshGuard2->isLocked($user))->toThrow(HttpException::class)
            ->and(fn () => $freshWeak2->flagged($user))->toThrow(HttpException::class);
    } finally {
        $failDb = false;
    }
});

it('CMS-013: authorizes ResourceController routes before DB lookup/redirect and skips empty bulk batches', function () {
    Product::createTables();
    usePanel(fn (Panel $panel) => $panel->plugin(new TestPlugin('shop', register: fn (Panel $p) => $p->resources(ProductResource::class))));
    app(SyncPermissions::class)->handle();

    $noPerms = adminUser(Panel::ACCESS);
    actingAs($noPerms);

    get('/admin/shop/products/999999/edit')->assertForbidden();
    put('/admin/shop/products/999999', ['name' => 'X'])->assertForbidden();
    delete('/admin/shop/products/999999')->assertForbidden();
    post('/admin/shop/products/999999/actions/publish')->assertForbidden();
    post('/admin/shop/products/bulk', ['action' => 'deactivate', 'ids' => [999999]])->assertForbidden();

    $updater = adminUser(Panel::ACCESS, 'shop.products.view', 'shop.products.update');
    actingAs($updater);
    $item = Product::query()->create(['name' => 'KeepActive', 'sku' => 'KA-1', 'price' => 10, 'active' => true]);
    post('/admin/shop/products/bulk', ['action' => 'deactivate', 'ids' => [999999]])->assertRedirect();
    expect($item->fresh()?->active)->toBeTrue();
});

it('CMS-015: rate limits pre-auth /mcp requests by IP and skips DB lookups on malformed bearer tokens', function () {
    usePanel();
    config(['sunrice-admin.ai.preauth_requests_per_minute' => 2]);
    $ip = '198.51.100.42';

    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => 'Bearer malformed-token'])
        ->assertUnauthorized();
    $tokenQueries = array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains((string) ($q['query'] ?? ''), 'sunrice_ai_tokens'));
    DB::disableQueryLog();
    expect($tokenQueries)->toBeEmpty();

    $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], ['Authorization' => 'Bearer sra_'.str_repeat('a', 40)])
        ->assertUnauthorized();

    $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list'], ['Authorization' => 'Bearer sra_'.str_repeat('b', 40)])
        ->assertTooManyRequests();
});

it('CMS-017: bounds per-user preference keys to MAX_KEYS and throttles preferences updates', function () {
    usePanel();
    $user = adminUser(Panel::ACCESS);
    actingAs($user);
    $preferences = app(Preferences::class);

    for ($i = 1; $i <= Preferences::MAX_KEYS; $i++) {
        $preferences->set($user, "key_{$i}", ['ok' => $i]);
    }

    expect(fn () => $preferences->set($user, 'key_overflow', ['no' => true]))
        ->toThrow(InvalidArgumentException::class);

    put('/admin/preferences/key_overflow', ['value' => ['no' => true]])
        ->assertSessionHasErrors('key');

    // Updating an existing key still succeeds.
    put('/admin/preferences/key_1', ['value' => ['ok' => 999]])->assertOk();

    // Route throttle:60,1 kicks in at 61st request from a single user/IP.
    $user2 = adminUser(Panel::ACCESS);
    actingAs($user2);
    for ($i = 1; $i <= 60; $i++) {
        put('/admin/preferences/key_1', ['value' => ['n' => $i]])->assertOk();
    }
    put('/admin/preferences/key_1', ['value' => ['n' => 61]])->assertTooManyRequests();
});

it('CMS-018: refuses TwoFactorLogin verify and resend for locked or de-authorized accounts', function () {
    usePanel();
    Notification::fake();
    app(SaveSettings::class)->handle(app(SecuritySettings::class), ['twoFactor' => true]);
    $guard = app(AccountGuard::class);

    // 1) Account locked after password step / code issuance.
    $lockedUser = adminUser(Panel::ACCESS);
    $lockedUser->forceFill(['email' => 'locked@example.com', 'password' => 'Correct-Pass-99!'])->save();

    post('/admin/login', ['email' => 'locked@example.com', 'password' => 'Correct-Pass-99!'])
        ->assertRedirect('/admin/login/code');

    $code1 = '';
    Notification::assertSentTo(new AnonymousNotifiable, LoginCode::class, function (LoginCode $mail) use (&$code1): bool {
        $code1 = $mail->code;

        return true;
    });

    $guard->lock($lockedUser, 'compromised');
    Notification::fake();
    post('/admin/login/code/resend');
    Notification::assertNothingSent();
    post('/admin/login/code', ['code' => $code1])->assertRedirect('/admin/login');
    assertGuest();

    // 2) Panel::ACCESS revoked after password step / code issuance.
    Notification::fake();
    $revokedUser = adminUser(Panel::ACCESS);
    $revokedUser->forceFill(['email' => 'revoked@example.com', 'password' => 'Correct-Pass-99!'])->save();

    post('/admin/login', ['email' => 'revoked@example.com', 'password' => 'Correct-Pass-99!'])
        ->assertRedirect('/admin/login/code');

    $code2 = '';
    Notification::assertSentTo(new AnonymousNotifiable, LoginCode::class, function (LoginCode $mail) use (&$code2): bool {
        $code2 = $mail->code;

        return true;
    });

    $revokedUser->roles()->detach();
    $revokedUser->revokePermissionTo(Panel::ACCESS);
    post('/admin/login/code', ['code' => $code2])->assertRedirect('/admin/login');
    assertGuest();
});

it('CMS-019: strips control chars and blocks obfuscated schemes in Action::urlFor()', function () {
    $model = new class extends Model {};

    expect(Action::make('bad1')->url("java\tscript:alert(1)")->urlFor($model))->toBeNull()
        ->and(Action::make('bad2')->url("\x00javascript:alert(1)")->urlFor($model))->toBeNull()
        ->and(Action::make('bad3')->url("\n//evil.example/phish")->urlFor($model))->toBeNull()
        ->and(Action::make('bad4')->url(' //evil.example/phish')->urlFor($model))->toBeNull()
        ->and(Action::make('bad5')->url('/\\evil.example')->urlFor($model))->toBeNull()
        ->and(Action::make('bad6')->url("https://example.com/\r\nfoo")->urlFor($model))->toBeNull()
        ->and(Action::make('good1')->url('https://example.com/item')->urlFor($model))->toBe('https://example.com/item')
        ->and(Action::make('good2')->url('http://example.com/item')->urlFor($model))->toBe('http://example.com/item')
        ->and(Action::make('good3')->url('/admin/items/1')->urlFor($model))->toBe('/admin/items/1')
        ->and(Action::make('good4')->url('?tab=details')->urlFor($model))->toBe('?tab=details');
});

it('CMS-020: redacts SendTestMail errors, pins AppUrl::signedRoute to APP_URL, and reads panel guard in Inertia', function () {
    usePanel();
    Notification::shouldReceive('route->notifyNow')->andThrow(new RuntimeException('SMTP_SECRET_CREDENTIAL_LEAK'));

    $mailer = app(SendTestMail::class);
    $caught = null;
    try {
        $mailer->handle('ops@example.com', 'test-limit');
    } catch (ActionFailed $e) {
        $caught = $e;
    }

    expect($caught)->not->toBeNull()
        ->and($caught?->getMessage())->toStartWith('Sending failed: ')
        ->and($caught?->getMessage())->not->toContain('SMTP_SECRET_CREDENTIAL_LEAK');

    config(['app.url' => 'https://cms.example']);
    app()->instance('request', Request::create('http://evil.example/trigger', 'GET', server: ['HTTP_HOST' => 'evil.example']));
    $signed = AppUrl::signedRoute('sunrice.admin.login');
    expect($signed)->toStartWith('https://cms.example/admin/login')
        ->toContain('signature=')
        ->not->toContain('evil.example');

    config([
        'auth.guards.custom_panel' => ['driver' => 'session', 'provider' => 'users'],
    ]);
    $panelUser = adminUser(Panel::ACCESS);
    actingAs($panelUser, 'web');
    $customPanel = Panel::make()->guard('custom_panel')->commandSearch('docs', fn (): string => '/admin/docs');
    $req = Request::create('/admin', 'GET');
    $req->setUserResolver(fn (?string $guard = null) => $guard === 'web' ? $panelUser : null);
    $shared = (new HandleInertiaRequests($customPanel))->share($req);
    $sunrice = $shared['sunrice']();
    expect($sunrice['commandSearches'])->toBe([])
        ->and($sunrice['richTextLinks'])->toBe([]);
});

it('pins every signed link to APP_URL, also after another link in the same request', function () {
    usePanel();
    config(['app.url' => 'https://cms.example']);
    app('url')->setRequest(Request::create('http://other.example/trigger'));
    URL::defaults(['locale' => 'id']);

    expect(route('sunrice.admin.login'))->toStartWith('http://other.example/admin/login');
    foreach ([1, 2] as $id) {
        $signed = AppUrl::signedRoute('sunrice.admin.login', ['id' => $id]);
        expect($signed)->toStartWith("https://cms.example/admin/login?id={$id}&signature=")
            ->and(URL::hasValidSignature(Request::create($signed)))->toBeTrue();
    }
    // The request's own links stay on its host, and keep their defaults.
    expect(route('sunrice.admin.login'))->toStartWith('http://other.example/admin/login')
        ->and(URL::getDefaultParameters())->toBe(['locale' => 'id']);
});
