<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Inertia\Testing\AssertableInertia as Assert;
use Sunrice\Admin\Actions\Permissions\SyncPermissions;
use Sunrice\Admin\Activity\Activity;
use Sunrice\Admin\Exceptions\PanelMisconfigured;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Panels;
use Sunrice\Admin\Preferences\Preferences;
use Sunrice\Admin\Resources\EditVersion;
use Sunrice\Admin\Resources\Forms\BelongsToSelect;
use Sunrice\Admin\Resources\Forms\Field;
use Sunrice\Admin\Resources\Forms\Form;
use Sunrice\Admin\Resources\Forms\MediaPicker;
use Sunrice\Admin\Resources\Forms\RichText;
use Sunrice\Admin\Resources\Forms\Section;
use Sunrice\Admin\Resources\Forms\Select;
use Sunrice\Admin\Resources\Forms\TextInput;
use Sunrice\Admin\Resources\NamedPanelRules;
use Sunrice\Admin\Resources\Resource;
use Sunrice\Admin\Resources\Tables\Action;
use Sunrice\Admin\Resources\Tables\Column;
use Sunrice\Admin\Resources\Tables\Filter;
use Sunrice\Admin\Resources\Tables\Table;
use Sunrice\Admin\Users\UserResource;
use Sunrice\Tests\Admin\Fixtures\CustomerPanelProvider;
use Sunrice\Tests\Admin\Fixtures\Label;
use Sunrice\Tests\Admin\Fixtures\Note;
use Sunrice\Tests\Admin\Fixtures\NoteResource;
use Sunrice\Tests\Admin\Fixtures\Site;
use Sunrice\Tests\Admin\Fixtures\SiteResource;
use Workbench\App\Models\User;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\call;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\post;
use function Pest\Laravel\put;
use function Pest\Laravel\withHeaders;

/*
 * Resources in a named panel: who may do what is their can() and nothing
 * else, and a record outside their query(), or that they may not view, is
 * as if it weren't there. Budi has a site and Sari has one; each way to a
 * record is tried by Budi on Sari's.
 */

require_once __DIR__.'/namedPanelHelpers.php';

beforeEach(function () {
    SiteResource::$refused = [];
    SiteResource::$form = null;
    SiteResource::$table = null;
});

/** The staff's own "sites" in the default panel: the same key, over other records. */
final class StaffSiteResource extends Resource
{
    protected static string $model = Note::class;

    public static function key(): string
    {
        return 'sites';
    }

    public static function form(Form $form): Form
    {
        return $form->schema([TextInput::make('title')->label('Staff title')]);
    }

    public static function table(Table $table): Table
    {
        return $table;
    }
}

/** The staff's screen of the very records the customers have. */
final class AllSitesResource extends Resource
{
    protected static string $model = Site::class;

    public static function form(Form $form): Form
    {
        return $form;
    }

    public static function table(Table $table): Table
    {
        return $table->exportable();
    }
}

/** Says who, but not which records. */
final class SitesWithoutQuery extends Resource
{
    protected static string $model = Site::class;

    public static function can(Authorizable $user, string $ability, ?Model $record = null): bool
    {
        return true;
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

function useSites(?Closure $staff = null, bool $first = false): void
{
    useCustomerPanel(fn (Panel $panel) => $panel->resources(SiteResource::class), first: $first, staff: $staff);
}

/** @return array{User, Site, Site, Site} Budi, signed in, his site, one he may not view, and Sari's */
function budiAndTheOthers(): array
{
    [$budi, $sari] = [aCustomer(), aCustomer('Sari')];
    $own = Site::query()->create(['user_id' => $budi->id, 'name' => 'Budi one']);
    $secret = Site::query()->create(['user_id' => $budi->id, 'name' => 'Budi secret', 'secret' => true]);
    $theirs = Site::query()->create(['user_id' => $sari->id, 'name' => 'Sari one']);
    customerSignsIn($budi);

    return [$budi, $own, $secret, $theirs];
}

/** @return list<string> the names in the list at this address */
function siteNames(string $query = ''): array
{
    $names = [];
    get('/app/sites'.$query)->assertOk()->assertInertia(function (Assert $page) use (&$names) {
        $names = array_column(array_column($page->toArray()['props']['rows']['data'], 'cells'), 'name');
    });
    asANewRequest();

    return $names;
}

/** What a person can tell from an answer to a request with this id in it. */
function whatItSays(TestResponse $response, int|string $id): array
{
    $says = [$response->getStatusCode(), $response->headers->get('Location'), session('error'), session('success'), session('errors')?->getMessages(),
        preg_replace(['/,\s*"trace".*$/s', '/nonce="[^"]+"/', "#sites\\\\?/\K{$id}\\b#"], ['', '', '{id}'], (string) $response->getContent())];
    asANewRequest();

    return $says;
}

it('shows people only what query() and can() let them see', function (bool $first) {
    useSites(first: $first);
    [$budi, $own, $secret, $theirs] = budiAndTheOthers();

    get('/app/sites')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Resources/Index', false)
        ->has('rows.data', 1)->where('rows.data.0.id', $own->id)
        ->where('can', ['create' => true, 'export' => true, 'trash' => true])
        ->where('navigation.0.items.0.key', 'resources.sites')->where('trashedCount', 0));
})->with(['staff panel first' => false, 'customer panel first' => true]);

it('finds no one else\'s by searching, filtering, sorting or paging', function (string $query, array $names) {
    SiteResource::$table = fn (Table $table) => $table->filters([
        Filter::make('status')->options(['draft' => 'Draft', 'live' => 'Live']),
        Filter::make('kind')->single()->options(['any' => 'Any'])->query(fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('status', 'live')->orWhereNotNull('name'))),
    ]);
    useSites();
    [, , , $theirs] = budiAndTheOthers();
    $label = Label::query()->create(['user_id' => $theirs->user_id, 'name' => 'Theirs']);
    $theirs->update(['label_id' => $label->id]);

    expect(siteNames($query))->toBe($names);
})->with([
    ['?search=one', ['Budi one']],
    ['?search=Sari', []],
    ['?search=Theirs', []],
    ['?search=secret', []],
    ['?filters[status]=draft', ['Budi one']],
    ['?filters[status][]=draft&filters[status][]=live', ['Budi one']],
    ['?filters[kind]=any', ['Budi one']],
    ['?filters[user_id]=2', ['Budi one']],
    ['?sort=-name', ['Budi one']],
    ['?sort=user_id', ['Budi one']],
    ['?page=2', []],
    ['?perPage=100&page=1', ['Budi one']],
    ['?status=trashed', []],
]);

it('refuses a query whose or would undo the person\'s own condition, instead of answering it', function (Closure $break, string $url) {
    $break();
    useSites();
    [, , , $theirs] = budiAndTheOthers();

    $response = get($url)->assertServerError();
    expect($response->exception)->toBeInstanceOf(PanelMisconfigured::class);
})->with([
    'a filter' => [function () {
        SiteResource::$table = fn (Table $table) => $table->filters([Filter::make('kind')->single()->options(['x' => 'X'])->query(fn (Builder $q) => $q->where('status', 'live')->orWhereNotNull('name'))]);
    }, '/app/sites?filters[kind]=x'],
    'an export with a filter' => [function () {
        SiteResource::$table = fn (Table $table) => $table->filters([Filter::make('kind')->single()->options(['x' => 'X'])->query(fn (Builder $q) => $q->where('status', 'live')->orWhereNotNull('name'))]);
    }, '/app/sites/export?filters[kind]=x'],
    'a relation field' => [function () {
        SiteResource::$form = fn (Form $form) => $form->schema([BelongsToSelect::make('label')->query(fn (Builder $q) => $q->where('user_id', auth()->id())->orWhere('user_id', 0))]);
    }, '/app/sites/options/label?q=x'],
]);

it('exports only what the list shows', function () {
    useSites();
    budiAndTheOthers();

    $csv = get('/app/sites/export')->assertOk()->streamedContent();
    expect($csv)->toContain('Budi one')->not->toContain('Budi secret')->not->toContain('Sari');
    asANewRequest();
    SiteResource::$refused = ['export'];
    get('/app/sites/export')->assertForbidden();
});

it('answers for a record the person may not see as for one that doesn\'t exist', function (string $method, string $path, array $data, bool $json) {
    useSites();
    [, $own, $secret, $theirs] = budiAndTheOthers();
    if (preg_match('/restore|force|revive/', $path.json_encode($data)) === 1) {
        Site::query()->delete();
    }
    $before = DB::table('sites')->get()->all();
    $try = function (int|string $id) use ($method, $path, $data, $json): array {
        $data = json_decode(str_replace('"{id}"', (string) $id, (string) json_encode($data)), true);
        $response = $json ? withHeaders(['Accept' => 'application/json'])->json($method, str_replace('{id}', (string) $id, $path), $data)
            : call($method, str_replace('{id}', (string) $id, $path), $data, server: ['HTTP_REFERER' => 'http://localhost/app/sites']);

        return whatItSays($response, $id);
    };

    $missing = $try(999999);
    expect($try($theirs->id))->toEqual($missing)->and($try($secret->id))->toEqual($missing)
        ->and($missing[0])->toBe(str_contains($path, 'bulk') ? 302 : 404)
        ->and(DB::table('sites')->get()->all())->toEqual($before)
        ->and(Activity::query()->where('subject_type', 'sites')->count())->toBe(0);
})->with([
    'the edit page' => ['GET', '/app/sites/{id}/edit', []],
    'saving' => ['PUT', '/app/sites/{id}', ['name' => 'Mine now']],
    'saving nothing valid' => ['PUT', '/app/sites/{id}', []],
    'deleting' => ['DELETE', '/app/sites/{id}', []],
    'an action' => ['POST', '/app/sites/{id}/actions/publish', []],
    'an action for the trash' => ['POST', '/app/sites/{id}/actions/revive', []],
    'restoring' => ['POST', '/app/sites/{id}/restore', []],
    'deleting for good' => ['DELETE', '/app/sites/{id}/force', []],
    'deleting several' => ['POST', '/app/sites/bulk', ['ids' => ['{id}'], 'action' => 'delete']],
    'an action on several' => ['POST', '/app/sites/bulk', ['ids' => ['{id}'], 'action' => 'archive']],
    'restoring several' => ['POST', '/app/sites/bulk', ['ids' => ['{id}'], 'action' => 'restore']],
    'deleting several for good' => ['POST', '/app/sites/bulk', ['ids' => ['{id}'], 'action' => 'force-delete']],
])->with(['a page' => false, 'JSON' => true]);

it('lets a person do with their own records what can() allows, and records it', function () {
    useSites();
    [, $own] = budiAndTheOthers();
    $page = get("/app/sites/{$own->id}/edit")->assertOk();
    asANewRequest();

    withHeaders([EditVersion::HEADER => $page->viewData('page')['props']['editVersion']])->put("/app/sites/{$own->id}", ['name' => 'Renamed', 'user_id' => 999])->assertSessionHasNoErrors()->assertRedirect();
    asANewRequest();
    post("/app/sites/{$own->id}/actions/publish")->assertSessionHas('success');
    asANewRequest();
    expect($own->refresh()->only(['name', 'status', 'user_id']))->toBe(['name' => 'Renamed', 'status' => 'live', 'user_id' => $own->user_id]);

    delete("/app/sites/{$own->id}")->assertRedirect('/app/sites');
    asANewRequest();
    expect(siteNames())->toBe([])->and(siteNames('?status=trashed'))->toBe(['Renamed']);
    post("/app/sites/{$own->id}/restore")->assertSessionHas('success');
    asANewRequest();
    post('/app/sites/bulk', ['ids' => [$own->id], 'action' => 'delete'])->assertSessionHas('success');
    asANewRequest();
    delete("/app/sites/{$own->id}/force")->assertSessionHas('success');
    expect(Site::withTrashed()->find($own->id))->toBeNull()
        ->and(Activity::query()->where('subject_type', 'sites')->orderBy('id')->pluck('action')->all())->toBe(['updated', 'publish', 'deleted', 'restored', 'deleted', 'permanently deleted'])
        ->and(Activity::query()->where('subject_type', 'sites')->pluck('via')->unique()->all())->toBe(['customer']);
});

it('acts on the person\'s own of the selected records, and never on another\'s', function (string $action) {
    useSites();
    [, $own, $secret, $theirs] = budiAndTheOthers();

    post('/app/sites/bulk', ['ids' => [$theirs->id, $own->id, $secret->id], 'action' => $action])->assertSessionHas('success');
    expect($theirs->refresh()->only(['status', 'deleted_at']))->toBe(['status' => 'draft', 'deleted_at' => null])
        ->and($secret->refresh()->only(['status', 'deleted_at']))->toBe(['status' => 'draft', 'deleted_at' => null])
        ->and(Activity::query()->where('subject_type', 'sites')->pluck('subject_id')->all())->toBe([(string) $own->id]);
})->with(['delete', 'archive']);

it('makes a record for the person signed in, whatever else is sent', function () {
    useSites();
    [$budi, , , $theirs] = budiAndTheOthers();

    get('/app/sites/create')->assertOk();
    asANewRequest();
    post('/app/sites', ['name' => 'New', 'user_id' => $theirs->user_id, 'secret' => true, 'id' => $theirs->id])->assertSessionHasNoErrors();
    $new = Site::query()->latest('id')->firstOrFail();
    expect($new->refresh()->only(['name', 'user_id', 'secret']))->toBe(['name' => 'New', 'user_id' => $budi->id, 'secret' => false])
        ->and($theirs->refresh()->name)->toBe('Sari one');
});

it('refuses what can() refuses, also to a super admin with every permission', function (string $ability, string $method, string $path, array $data) {
    useSites();
    [$budi, $own] = budiAndTheOthers();
    app(SyncPermissions::class)->handle();
    $budi->assignRole('super-admin');
    Gate::before(fn (): bool => true);
    if (str_contains($path, 'restore') || str_contains($path, 'force')) {
        $own->delete();
    }
    $before = DB::table('sites')->get()->all();
    SiteResource::$refused = [$ability];

    call($method, str_replace('{id}', (string) $own->id, $path), str_contains($path, 'bulk') ? ['ids' => [$own->id], ...$data] : $data)->assertForbidden();
    expect(DB::table('sites')->get()->all())->toEqual($before);
})->with([
    ['view', 'GET', '/app/sites', []],
    ['view', 'GET', '/app/sites/export', []],
    ['export', 'GET', '/app/sites/export', []],
    ['view', 'GET', '/app/sites/options/label', []],
    ['create', 'GET', '/app/sites/create', []],
    ['create', 'POST', '/app/sites', ['name' => 'New']],
    ['update', 'GET', '/app/sites/{id}/edit', []],
    ['update', 'PUT', '/app/sites/{id}', ['name' => 'Other']],
    ['update', 'POST', '/app/sites/{id}/actions/publish', []],
    ['delete', 'DELETE', '/app/sites/{id}', []],
    ['delete', 'POST', '/app/sites/{id}/restore', []],
    ['delete', 'DELETE', '/app/sites/{id}/force', []],
    ['view', 'POST', '/app/sites/bulk', ['action' => 'delete']],
    ['delete', 'POST', '/app/sites/bulk', ['action' => 'delete']],
    ['update', 'POST', '/app/sites/bulk', ['action' => 'archive']],
    ['delete', 'POST', '/app/sites/bulk', ['action' => 'restore']],
    ['delete', 'POST', '/app/sites/bulk', ['action' => 'force-delete']],
]);

it('sends guests to the app\'s sign-in from every address of a resource', function () {
    useSites();
    [, $own] = budiAndTheOthers();
    Auth::guard('customer')->logout();
    session()->flush();
    asANewRequest();
    $routes = array_filter(Route::getRoutes()->getRoutes(), fn ($route): bool => str_starts_with((string) $route->getName(), 'sunrice.customer.sites.'));
    expect($routes)->toHaveCount(12);
    foreach ($routes as $route) {
        call($route->methods()[0], '/'.str_replace(['{record}', '{action}', '{field}'], [(string) $own->id, 'publish', 'label'], $route->uri()))->assertRedirect('/sign-in');
        asANewRequest();
    }
    expect($own->refresh()->status)->toBe('draft');
});

it('offers and accepts only the related records the person may see', function () {
    useSites();
    [$budi, $own, , $theirs] = budiAndTheOthers();
    $mine = Label::query()->create(['user_id' => $budi->id, 'name' => 'Mine']);
    $foreign = Label::query()->create(['user_id' => $theirs->user_id, 'name' => 'Foreign']);

    foreach (['label', 'labels'] as $field) {
        getJson("/app/sites/options/{$field}?q=")->assertExactJson(['options' => [['value' => $mine->id, 'label' => 'Mine']]]);
        asANewRequest();
        getJson("/app/sites/options/{$field}?q=Foreign")->assertExactJson(['options' => []]);
        asANewRequest();
        // Another's answers as one that doesn't exist, on both forms.
        $says = [];
        foreach ([$foreign->id, 999999] as $id) {
            foreach ([['POST', '/app/sites'], ['PUT', "/app/sites/{$own->id}"]] as [$method, $url]) {
                $response = $this->json($method, $url, ['name' => 'X', $field => $field === 'label' ? $id : [$mine->id, $id]])->assertUnprocessable()->assertJsonValidationErrors($field);
                $says[$id][] = $response->json('errors');
                asANewRequest();
            }
        }
        expect($says[$foreign->id])->toBe($says[999999]);
    }
    expect($own->refresh()->label_id)->toBeNull()->and($own->labels()->count())->toBe(0)->and(Site::query()->count())->toBe(3);

    put("/app/sites/{$own->id}", ['name' => 'X', 'label' => $mine->id, 'labels' => [$mine->id]])->assertSessionHasNoErrors();
    expect($own->refresh()->label_id)->toBe($mine->id)->and($own->labels()->pluck('labels.id')->all())->toBe([$mine->id]);
});

it('neither shows nor drops a related record the person can\'t see that someone else chose', function (bool $required) {
    SiteResource::$form = fn (Form $form) => $form->schema(array_map(fn ($field) => $field->required($required), $form->fields('edit')));
    useSites();
    [$budi, $own, , $theirs] = budiAndTheOthers();
    $mine = Label::query()->create(['user_id' => $budi->id, 'name' => 'Mine']);
    $foreign = Label::query()->create(['user_id' => $theirs->user_id, 'name' => 'Foreign']);
    $own->update(['label_id' => $foreign->id]);
    $own->labels()->attach([$foreign->id => ['position' => 7], $mine->id => ['position' => 8]]);

    $response = get("/app/sites/{$own->id}/edit")->assertOk();
    $props = $response->viewData('page')['props'];
    expect(json_encode($props))->not->toContain('Foreign')->and($props['values'])->toMatchArray(['label' => null, 'labels' => [$mine->id]]);
    asANewRequest();

    // The form as it was shown, with the version it had.
    withHeaders([EditVersion::HEADER => $props['editVersion']])->put("/app/sites/{$own->id}", [...$props['values'], 'name' => 'Renamed'])->assertSessionHasNoErrors();
    asANewRequest();
    $this->flushHeaders();
    $labels = fn (): array => DB::table('label_site')->where('site_id', $own->id)->orderBy('label_id')->pluck('position', 'label_id')->all();
    expect($own->refresh()->only(['name', 'label_id']))->toBe(['name' => 'Renamed', 'label_id' => $foreign->id])
        ->and($labels())->toBe([$mine->id => 0, $foreign->id => 7]);

    put("/app/sites/{$own->id}", ['name' => 'Renamed', 'label' => $mine->id, 'labels' => []])->assertSessionHasNoErrors();
    asANewRequest();
    expect($own->refresh()->label_id)->toBe($mine->id)->and($labels())->toBe([$foreign->id => 7]);

    // Their own choice they can only leave out when it isn't required.
    $response = put("/app/sites/{$own->id}", ['name' => 'Renamed', 'label' => null, 'labels' => []]);
    $required ? $response->assertSessionHasErrors('label') : $response->assertSessionHasNoErrors();
})->with(['required' => true, 'not required' => false]);

it('doesn\'t boot with a resource that isn\'t safe there', function (string $class, Closure $make, string $message, bool $first) {
    $make();
    $boot = fn () => useCustomerPanel(fn (Panel $panel) => $panel->resources($class), first: $first,
        staff: $class === AllSitesResource::class ? fn (Panel $panel) => $panel->resources(AllSitesResource::class) : null);
    expect($boot)->toThrow(PanelMisconfigured::class, $message);
})->with([
    'no can()' => [NoteResource::class, fn () => null, 'it needs a can() of its own, which says who may do what'],
    'no query()' => [SitesWithoutQuery::class, fn () => null, 'it needs a query() of its own, which says which records there are for the person signed in'],
    'the staff\'s users' => [UserResource::class, fn () => null, 'it\'s the default panel\'s'],
    'one of the staff\'s' => [AllSitesResource::class, fn () => null, 'it\'s the default panel\'s'],
    'the media library' => [SiteResource::class, fn () => SiteResource::$form = fn (Form $form) => $form->schema([Section::make('Photo')->schema([MediaPicker::make('photo')])]), 'its field "photo" shows the media library'],
    'images from it' => [SiteResource::class, fn () => SiteResource::$form = fn (Form $form) => $form->schema([RichText::make('text')]), 'its field "text" offers images from the media library'],
    'media in an action' => [SiteResource::class, fn () => SiteResource::$table = fn (Table $table) => $table->actions([Action::make('cover')->form(MediaPicker::make('photo'))->handle(fn () => null)]), 'its field "photo" shows the media library'],
    'a relation without query()' => [SiteResource::class, fn () => SiteResource::$form = fn (Form $form) => $form->schema([BelongsToSelect::make('label')]), 'its field "label" needs a ->query()'],
    'a value no one may have' => [SiteResource::class, fn () => SiteResource::$form = fn (Form $form) => $form->schema([TextInput::make('name')->unique()]), 'its field "name" is ->unique()'],
])->with(['staff panel first' => false, 'customer panel first' => true]);

it('doesn\'t boot with a rule that looks a value up among everyone\'s records', function (Closure $rules) {
    $message = 'its field "name" has a "unique" or "exists" rule, which tells that a record the person can\'t see has the value: check it in the resource\'s validateRecord()';
    useSites();
    foreach ([
        fn () => SiteResource::$form = fn (Form $form) => $form->schema([Section::make('Site')->schema([TextInput::make('name')->rules($rules())])]),
        fn () => SiteResource::$form = fn (Form $form) => $form->schema([Select::make('name')->options(['a' => 'A'])->other(rules: $rules())]),
        fn () => SiteResource::$table = fn (Table $table) => $table->actions([Action::make('rename')->form(TextInput::make('name')->rules($rules()))->handle(fn () => null)]),
    ] as $make) {
        [SiteResource::$form, SiteResource::$table] = [null, null];
        $make();
        // What the app does with each resource as it boots.
        expect(fn () => NamedPanelRules::check(SiteResource::class))->toThrow(PanelMisconfigured::class, $message);
    }
})->with([
    'Rule::unique()' => [fn () => ['min:3', Rule::unique('sites', 'name')]],
    'Rule::exists(), narrowed' => [fn () => [Rule::exists('sites', 'name')->where('user_id', 1)]],
    'unique:' => [fn () => ['unique:sites,name']],
    'exists:' => [fn () => ['exists:sites']],
    'as Laravel also reads it' => [fn () => [' Unique:sites']],
    'in a string of rules' => [fn () => ['min:3|exists:sites,name']],
    'in an array' => [fn () => [['unique', 'sites', 'name']]],
    'in an array of rules' => [fn () => [['min:3', 'exists:sites,name']]],
    'on a condition' => [fn () => [Rule::when(fn () => false, ['unique:sites,name'])]],
    'unless a condition' => [fn () => [Rule::when(true, 'min:3', 'min:4|unique:sites,name')]],
    'in one of several' => [fn () => [Rule::anyOf([['integer'], ['string', Rule::unique('sites', 'name')]])]],
    'in a password\'s rules' => [fn () => [Password::min(8)->rules(['unique:sites,name'])]],
]);

it('refuses such a rule from a closure before it answers, and in a field of the app\'s own', function (Closure $field) {
    SiteResource::$form = fn (Form $form) => $form->schema([$field()]);
    SiteResource::$table = fn (Table $table) => $table->actions([Action::make('rename')->form($field())->handle(fn () => null)]);
    useSites();
    [, $own] = budiAndTheOthers();

    foreach (['Sari one', 'Free'] as $name) {
        foreach ([fn () => post('/app/sites', ['name' => $name]), fn () => put("/app/sites/{$own->id}", ['name' => $name]), fn () => post("/app/sites/{$own->id}/actions/rename", ['name' => $name])] as $send) {
            expect($send()->assertServerError()->exception)->toBeInstanceOf(PanelMisconfigured::class)
                ->and($own->refresh()->name)->toBe('Budi one');
            asANewRequest();
        }
    }
})->with([
    'Rule::when()' => [fn () => TextInput::make('name')->rules([Rule::when(true, fn () => ['unique:sites,name'])])],
    'Rule::forEach()' => [fn () => TextInput::make('name')->rules([Rule::forEach(fn () => [Rule::exists('sites', 'name')])])],
    'after a pattern' => [fn () => TextInput::make('name')->rules([Rule::when(true, 'regex:/./|unique:sites,name')])],
    'a Stringable' => [fn () => TextInput::make('name')->rules([str('unique:sites,name')])],
    'beside a select\'s options' => [fn () => Select::make('name')->options(['a' => 'A'])->other(rules: [Rule::when(true, fn () => ['unique:sites,name'])])],
    'its own field' => [fn () => LooksUpField::make('name')],
]);

/** A field of the app's own, whose rules nothing shows until it's validated. */
final class LooksUpField extends Field
{
    public function type(): string
    {
        return 'text';
    }

    protected function typeRules(): array
    {
        return ['unique:sites,name'];
    }
}

it('doesn\'t boot with a table or a form that reads related records', function (Closure $make, string $message) {
    $make();
    expect(fn () => useSites())->toThrow(PanelMisconfigured::class, $message);
})->with([
    'a relation\'s attribute' => [fn () => SiteResource::$table = fn (Table $table) => $table->columns([Column::make('label.name')]), 'its column "label.name" reads a related record, which the person may not be allowed to see: give it ->state()'],
    'searched' => [fn () => SiteResource::$table = fn (Table $table) => $table->columns([Column::make('label.name')->searchable()]), 'its column "label.name" reads'],
    'shown differently' => [fn () => SiteResource::$table = fn (Table $table) => $table->columns([Column::make('labels.name')->format(fn () => 'x')]), 'its column "labels.name" reads'],
    'a relation itself' => [fn () => SiteResource::$table = fn (Table $table) => $table->columns([Column::make('label')]), 'its column "label" reads'],
    'a filter on another table' => [fn () => SiteResource::$table = fn (Table $table) => $table->filters([Filter::make('labels.name')->options(['a' => 'A'])]), 'its filter "labels.name" looks in another table'],
    'sorted by another table' => [fn () => SiteResource::$table = fn (Table $table) => $table->defaultSort('-labels.name'), 'its default sort "-labels.name" is not'],
    'a field with a relation\'s name' => [fn () => SiteResource::$form = fn (Form $form) => $form->schema([Section::make('Site')->schema([TextInput::make('label')->disabled()])]), 'its field "label" reads a related record'],
]);

it('shows a related record\'s name through a state() that checks it, and takes what only looks like a rule or a relation', function () {
    SiteResource::$table = fn (Table $table) => $table->filters([Filter::make('labels.name')->options(['Mine' => 'Mine'])->query(fn (Builder $q, string $name) => $q->whereRelation('labels', 'name', $name))]);
    SiteResource::$form = fn (Form $form) => $form->schema([
        TextInput::make('name')->rules([Rule::in(['unique', 'exists', 'Mine']), 'regex:/^(unique|exists:x)$/', 'not_regex:/^(a|unique:x)$/', fn (string $attribute, mixed $value, Closure $fail) => null]),
        TextInput::make('label')->disabled()->loadUsing(fn () => 'worked out'),
    ]);
    useSites();
    [$budi, $own, , $theirs] = budiAndTheOthers();
    [$mine, $foreign] = [Label::query()->create(['user_id' => $budi->id, 'name' => 'My label']), Label::query()->create(['user_id' => $theirs->user_id, 'name' => 'Foreign label'])];

    foreach ([[$mine, 'My label'], [$foreign, null]] as [$label, $shown]) {
        $own->update(['label_id' => $label->id]);
        get('/app/sites')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Resources/Index', false)->where('rows.data.0.cells', fn ($cells) => collect($cells)->contains($shown)))->assertDontSee('Foreign');
        asANewRequest();
        expect(get('/app/sites/export')->streamedContent())->not->toContain('Foreign');
        asANewRequest();
        expect(siteNames('?search=Foreign'))->toBe([]);
        asANewRequest();
    }
    put("/app/sites/{$own->id}", ['name' => 'unique'])->assertSessionHasNoErrors();
    expect($own->refresh()->name)->toBe('unique');
});

it('leaves all of that to the staff\'s own panel', function () {
    useSites(fn (Panel $panel) => $panel->resources(StaffLabelledSites::class));
    app(SyncPermissions::class)->handle();
    [, , , $theirs] = budiAndTheOthers();
    $theirs->update(['label_id' => Label::query()->create(['user_id' => $theirs->user_id, 'name' => 'Theirs'])->id]);
    actingAs(aCustomer('Rina')->assignRole(SyncPermissions::superAdminRole()));

    get('/admin/labelled?search=Theirs')->assertOk()->assertInertia(fn (Assert $page) => $page->component('Resources/Index', false)->has('rows.data', 1));
    post('/admin/labelled', ['name' => 'Sari one'])->assertSessionHasErrors('name');
    post('/admin/labelled', ['name' => 'New'])->assertSessionHasNoErrors();
});

final class StaffLabelledSites extends Resource
{
    protected static string $model = Site::class;

    public static function key(): string
    {
        return 'labelled';
    }

    public static function form(Form $form): Form
    {
        return $form->schema([TextInput::make('name')->rules([Rule::unique('sites', 'name')])]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([Column::make('name'), Column::make('label.name')->searchable()]);
    }
}

it('keeps each panel to its own records, search, menu and preferences when both have a resource with the same key', function (bool $first) {
    useSites(fn (Panel $panel) => $panel->resources(StaffSiteResource::class), $first);
    [$budi, $own] = budiAndTheOthers();
    Note::query()->create(['title' => 'Staff note']);
    app(SyncPermissions::class)->handle();
    $budi->assignRole('super-admin');
    $key = 'table.resources.sites';
    $prefer = fn (string $url, int $perPage): TestResponse => $this->putJson($url, ['value' => ['columns' => null, 'perPage' => $perPage]]);

    $prefer("/app/preferences/{$key}", 10)->assertSuccessful();
    asANewRequest();
    get('/app/sites')->assertInertia(fn (Assert $page) => $page->where('rows.data.0.title', 'Budi one')->has('rows.data', 1)
        ->where('preferences.perPage', 10)->where('resource.path', 'sites'));
    asANewRequest();

    actingAs($budi, 'web');
    get('/admin/sites')->assertOk()->assertInertia(fn (Assert $page) => $page->where('rows.data.0.title', 'Staff note')->where('rows.total', 1)->where('preferences.perPage', null));
    $prefer("/admin/preferences/{$key}", 50)->assertSuccessful();
    expect(app(Preferences::class)->table($budi, $key)['perPage'])->toBe(50)
        ->and(Panels::run('customer', fn () => app(Preferences::class)->table($budi, $key)['perPage']))->toBe(10);
})->with(['staff panel first' => false, 'customer panel first' => true]);

it('leaves the staff\'s roles, permissions and resources as they are without it', function () {
    config(['auth.guards.customer' => ['driver' => 'session', 'provider' => 'users']]);
    usePanel(fn (Panel $panel): Panel => $panel->resources(StaffSiteResource::class));
    $boss = aCustomer('Boss');
    $seen = function () use ($boss): array {
        app(SyncPermissions::class)->handle();
        actingAs($boss->assignRole('super-admin'), 'web');
        $props = get('/admin/roles/create')->assertOk()->viewData('page')['props'];
        $names = DB::table('permissions')->orderBy('name')->get(['name', 'guard_name'])->all();
        asANewRequest();

        return [$props['sections'], $props['values'], $props['navigation'], $names, array_keys(app(Panel::class)->getResources()), DB::table('role_has_permissions')->count()];
    };
    $alone = $seen();
    CustomerPanelProvider::$configure = fn (Panel $panel): Panel => CustomerPanelProvider::complete($panel)->resources(SiteResource::class);
    bootProviders(CustomerPanelProvider::as('customer'));

    expect($seen())->toEqual($alone)->and(json_encode($alone))->toContain('sites.view');
});

it('leads from a customer\'s line in the activity log only to the staff\'s screen of the same records', function (string $staff, bool $linked) {
    useSites(fn (Panel $panel) => $panel->resources($staff));
    app(SyncPermissions::class)->handle();
    [, $own] = budiAndTheOthers();
    put("/app/sites/{$own->id}", ['name' => 'Renamed'])->assertSessionHasNoErrors();
    asANewRequest();

    actingAs(aCustomer('Boss')->assignRole('super-admin'), 'web');
    $lines = get('/admin/activity')->assertOk()->viewData('page')['props']['rows']['data'];
    $line = collect($lines)->firstWhere('type', 'sites');
    expect($line['subject'])->toBe('Renamed')->and($line['url'])->toBe($linked ? "/admin/sites/{$own->id}/edit" : null);
})->with([
    'other records' => [StaffSiteResource::class, false],
    'the same records' => [AllSitesResource::class, true],
]);

it('checks a resource\'s query also in a route from the route cache', function () {
    useSites();
    [, , , $theirs] = budiAndTheOthers();
    cacheRoutes();
    expect(siteNames())->toBe(['Budi one']);
    get("/app/sites/{$theirs->id}/edit")->assertNotFound();
});
