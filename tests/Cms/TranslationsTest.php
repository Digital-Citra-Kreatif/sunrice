<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Sunrice\Admin\Panel;
use Sunrice\Cms\Actions\Entries\CreateEntry;
use Sunrice\Cms\Actions\Entries\CreateTranslation;
use Sunrice\Cms\Actions\Entries\DeleteTranslation;
use Sunrice\Cms\Actions\Entries\DiscardChanges;
use Sunrice\Cms\Actions\Entries\PublishEntry;
use Sunrice\Cms\Actions\Entries\SaveDraft;
use Sunrice\Cms\CmsPlugin;
use Sunrice\Cms\Fields\HydrationContext;
use Sunrice\Cms\Models\Blueprint;
use Sunrice\Cms\Models\Collection;
use Sunrice\Cms\Models\EntryTranslation;
use Sunrice\Cms\Models\Fieldset;
use Sunrice\Cms\Models\Revision;
use Sunrice\Cms\Support\Locales;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\delete;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\put;

beforeEach(function () {
    config(['sunrice-cms.locales' => ['en', 'id']]);
    actingAs(adminUser());
    Blueprint::query()->create(['handle' => 'product', 'title' => 'Product', 'fields' => [
        ['handle' => 'intro', 'type' => 'textarea', 'required' => true],
        ['handle' => 'price', 'type' => 'number', 'required' => true],
        ['handle' => 'tagline', 'type' => 'text', 'translatable' => false],
    ]]);
    $this->products = Collection::query()->create(['handle' => 'products', 'title' => 'Products', 'blueprint' => 'product']);
    $this->main = app(CreateEntry::class)->handle($this->products, ['title' => 'Coffee', 'data' => ['intro' => 'Strong coffee', 'price' => 30, 'tagline' => 'Brewed daily']]);
});

it('adds a language as a draft copied from the main one', function () {
    $id = app(CreateTranslation::class)->handle($this->main->entry, 'id');

    expect($id->only(['locale', 'status', 'draft_title', 'draft_slug']))->toBe(['locale' => 'id', 'status' => 'draft', 'draft_title' => 'Coffee', 'draft_slug' => 'coffee'])
        ->and($id->draft_data['intro'])->toBe('Strong coffee')
        ->and($id->isMain())->toBeFalse()
        ->and($this->main->isMain())->toBeTrue();
});

it('refuses unknown or existing languages', function (string $locale) {
    app(CreateTranslation::class)->handle($this->main->entry, $locale);
})->with(['fr', 'en'])->throws(ValidationException::class);

it('leaves shared fields to the main language', function () {
    $id = app(CreateTranslation::class)->handle($this->main->entry, 'id');

    // Translating doesn't need the shared, required price, and doesn't change it.
    app(SaveDraft::class)->handle($id, ['title' => 'Kopi', 'data' => ['intro' => 'Kopi kental', 'price' => 99, 'tagline' => 'Diseduh']]);
    app(PublishEntry::class)->handle($id);
    app(PublishEntry::class)->handle($this->main);

    $values = $id->fresh()?->values(new HydrationContext('id'));
    expect($values)->toMatchArray(['intro' => 'Kopi kental', 'price' => 30, 'tagline' => 'Brewed daily'])
        ->and($this->main->fresh()?->values()['price'])->toBe(30);

    // The main language's changes show in every language.
    app(SaveDraft::class)->handle($this->main->fresh() ?? $this->main, ['data' => ['price' => 35]]);
    expect($id->fresh()?->values(new HydrationContext('id', preview: true))['price'])->toBe(35)
        ->and($id->fresh()?->values(new HydrationContext('id'))['price'])->toBe(30);
});

it('stores only the translated fields in other languages, and reads the shared ones from the main one', function () {
    $id = app(CreateTranslation::class)->handle($this->main->entry, 'id');
    expect($id->draft_data)->toBe(['intro' => 'Strong coffee']);

    // Values it holds of shared fields (from when they were translated) stay stored, out of sight.
    $id->forceFill(['draft_data' => ['intro' => 'Kopi', 'price' => 1, 'tagline' => 'Stale']])->save();
    app(SaveDraft::class)->handle($id, ['data' => ['intro' => 'Kopi kental', 'price' => 2, 'tagline' => 'Sent']]);
    expect($id->fresh()?->draft_data)->toBe(['intro' => 'Kopi kental', 'price' => 1, 'tagline' => 'Stale']);

    // Search text and templates read the main language's shared fields, live and in a preview, also after they change.
    app(PublishEntry::class)->handle($this->main);
    app(PublishEntry::class)->handle($id->fresh() ?? $id);
    expect($id->fresh()?->search_text)->toBe('Kopi kental Brewed daily')
        ->and($id->fresh()?->completeData())->toBe(['intro' => 'Kopi kental', 'price' => 30, 'tagline' => 'Brewed daily']);

    app(SaveDraft::class)->handle($this->main->fresh() ?? $this->main, ['data' => ['tagline' => 'Roasted here']]);
    expect($id->fresh()?->completeData(draft: true)['tagline'])->toBe('Roasted here')
        ->and($id->fresh()?->search_text)->toBe('Kopi kental Brewed daily');
    app(PublishEntry::class)->handle($this->main->fresh() ?? $this->main);
    expect($id->fresh()?->search_text)->toBe('Kopi kental Roasted here')
        ->and(Revision::query()->where('entry_translation_id', $id->id)->firstOrFail()->data)->toBe(['intro' => 'Kopi kental', 'price' => 1, 'tagline' => 'Stale']);
});

it('keeps each language\'s slug unique on its own', function () {
    // Another entry already uses "coffee" in Indonesian.
    app(CreateEntry::class)->handle($this->products, ['title' => 'Kopi', 'slug' => 'coffee', 'data' => ['intro' => 'x', 'price' => 1], 'locale' => 'id']);

    expect(app(CreateTranslation::class)->handle($this->main->entry, 'id')->draft_slug)->toBe('coffee-2');
});

it('removes a language but never the main one', function () {
    $id = app(CreateTranslation::class)->handle($this->main->entry, 'id');
    app(DeleteTranslation::class)->handle($id);

    expect(EntryTranslation::query()->pluck('locale')->all())->toBe(['en'])
        ->and(fn () => app(DeleteTranslation::class)->handle($this->main))->toThrow(ValidationException::class, 'main language');
});

it('sends shared rich text as a display value and leaves it unchanged on a translation save', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    actingAs(adminUser(Panel::ACCESS, 'cms.entries.view', 'cms.entries.update'));
    $blueprint = Blueprint::query()->where('handle', 'product')->sole();
    $blueprint->update(['fields' => [...$blueprint->fields, ['handle' => 'shared_copy', 'type' => 'rich_text', 'translatable' => false]]]);

    $shared = '<p>Shared <strong>body</strong></p>';
    $main = app(CreateEntry::class)->handle(Collection::query()->findOrFail($this->products->id), ['title' => 'Tea', 'data' => ['intro' => 'Fresh', 'price' => 20, 'shared_copy' => $shared]]);
    $other = app(CreateTranslation::class)->handle($main->entry, 'id');

    get(entryEditUrl($main->entry_id, 'id'))->assertInertia(fn (Assert $page) => $page
        ->where('sharedValues.shared_copy', $shared)->where('values.data.shared_copy', $shared));
    put("/admin/cms/entries/{$main->entry_id}", [
        'locale' => 'id', 'version' => $other->version, 'title' => 'Teh',
        'data' => ['intro' => 'Segar', 'shared_copy' => '<p>Local only</p>'],
    ])->assertSessionHasNoErrors();

    expect($main->refresh()->draft_data['shared_copy'])->toBe($shared)
        ->and($other->refresh()->draft_data)->not->toHaveKey('shared_copy');
});

it('edits each language in the editor', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    actingAs(adminUser(Panel::ACCESS, 'cms.entries.view', 'cms.entries.create', 'cms.entries.update', 'cms.entries.publish', 'cms.entries.delete'));
    $entry = $this->main->entry;

    get(entryEditUrl($entry->id))->assertInertia(fn (Assert $page) => $page
        ->where('entry.locale', 'en')->where('entry.isMain', true)->where('shared', [])
        ->where('locales', [['code' => 'en', 'name' => Locales::displayName('en'), 'main' => true, 'status' => 'draft', 'outdated' => false], ['code' => 'id', 'name' => Locales::displayName('id'), 'main' => false, 'status' => null, 'outdated' => false]]));
    get(entryEditUrl($entry->id, 'id'))->assertNotFound();

    post("/admin/cms/entries/{$entry->id}/translations", ['locale' => 'id'])->assertRedirect(entryEditUrl($entry->id, 'id'));
    get(entryEditUrl($entry->id, 'id'))->assertInertia(fn (Assert $page) => $page
        ->where('entry.locale', 'id')->where('entry.isMain', false)
        ->where('shared', ['price', 'tagline'])
        ->where('sharedValues', ['price' => 30, 'tagline' => 'Brewed daily']));

    put("/admin/cms/entries/{$entry->id}", ['locale' => 'id', 'title' => 'Kopi', 'publish' => true])->assertSessionHasNoErrors();
    expect($entry->translations()->where('locale', 'id')->first()?->only(['title', 'status']))->toBe(['title' => 'Kopi', 'status' => 'published'])
        ->and($this->main->fresh()?->status)->toBe('draft');

    get('/admin/cms/collections/products/entries')->assertInertia(fn (Assert $page) => $page
        ->where('entries.data.0.locales.1', ['code' => 'id', 'name' => Locales::displayName('id'), 'main' => false, 'status' => 'published', 'outdated' => false]));

    delete("/admin/cms/entries/{$entry->id}/translations/id")->assertRedirect(entryEditUrl($entry->id));
    delete("/admin/cms/entries/{$entry->id}/translations/en")->assertSessionHasErrors('locale');
});

it('marks a translation outdated when the main language changes after it', function () {
    $id = app(CreateTranslation::class)->handle($this->main->entry, 'id');
    expect($id->main_version)->toBe($this->main->version)->and($id->fresh()?->isOutdated())->toBeFalse();

    app(SaveDraft::class)->handle($this->main, ['title' => 'Coffee, stronger']);
    $id = EntryTranslation::query()->findOrFail($id->id);
    expect($id->isOutdated())->toBeTrue()
        ->and($this->main->fresh()?->isOutdated())->toBeFalse(); // never the main one

    // Saving the translation brings it up to date with the main one as it is now.
    app(SaveDraft::class)->handle($id, ['title' => 'Kopi']);
    expect($id->fresh()?->isOutdated())->toBeFalse()->and($id->fresh()?->main_version)->toBe($this->main->fresh()?->version);

    // So does publishing it.
    app(PublishEntry::class)->handle($this->main->fresh());
    expect($id->fresh()?->isOutdated())->toBeTrue();
    app(PublishEntry::class)->handle($id->fresh());
    expect($id->fresh()?->isOutdated())->toBeFalse();
});

it('leaves other languages up to date when the main one\'s changes are discarded', function () {
    app(PublishEntry::class)->handle($this->main);
    $id = app(CreateTranslation::class)->handle($this->main->entry, 'id');
    app(PublishEntry::class)->handle($id);

    // A draft of the main language marks the other outdated; discarding it takes that back.
    app(SaveDraft::class)->handle($this->main->fresh(), ['title' => 'Coffee, stronger']);
    app(SaveDraft::class)->handle($this->main->fresh(), ['title' => 'Coffee, strongest']);
    expect($id->fresh()?->isOutdated())->toBeTrue();
    app(DiscardChanges::class)->handle($this->main->fresh());
    expect($id->fresh()?->isOutdated())->toBeFalse()
        ->and($this->main->fresh()?->title)->toBe('Coffee');

    // Outdated by a published change, it stays so when a later draft is discarded.
    app(SaveDraft::class)->handle($this->main->fresh(), ['title' => 'Coffee, stronger']);
    app(PublishEntry::class)->handle($this->main->fresh());
    app(SaveDraft::class)->handle($this->main->fresh(), ['title' => 'Coffee, strongest']);
    app(DiscardChanges::class)->handle($this->main->fresh());
    expect($id->fresh()?->isOutdated())->toBeTrue();
});

it('shows outdated translations in the editor and the list', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    actingAs(adminUser(Panel::ACCESS, 'cms.entries.view'));
    $entry = $this->main->entry;
    app(CreateTranslation::class)->handle($entry, 'id');
    app(SaveDraft::class)->handle($this->main, ['title' => 'Coffee, stronger']);

    get(entryEditUrl($entry->id))->assertInertia(fn (Assert $page) => $page
        ->where('locales.0.outdated', false)->where('locales.1.outdated', true));
    get('/admin/cms/collections/products/entries')->assertInertia(fn (Assert $page) => $page
        ->where('entries.data.0.locales.1.outdated', true));
});

it('shares the shared fields inside translated groups, rows and blocks with the main language', function () {
    Fieldset::query()->create(['handle' => 'quote', 'title' => 'Quote', 'fields' => [
        ['handle' => 'text', 'type' => 'text'],
        ['handle' => 'stars', 'type' => 'number'],
    ]]);
    Blueprint::query()->create(['handle' => 'menu', 'title' => 'Menu', 'fields' => [
        ['handle' => 'hero', 'type' => 'group', 'fields' => [['handle' => 'title', 'type' => 'text'], ['handle' => 'dark', 'type' => 'toggle']]],
        ['handle' => 'dishes', 'type' => 'repeater', 'fields' => [['handle' => 'name', 'type' => 'text'], ['handle' => 'price', 'type' => 'number']]],
        ['handle' => 'blocks', 'type' => 'flexible', 'config' => ['blocks' => ['quote']]],
    ]]);
    $menus = Collection::query()->create(['handle' => 'menus', 'title' => 'Menus', 'blueprint' => 'menu']);
    $main = app(CreateEntry::class)->handle($menus, ['title' => 'Lunch', 'data' => [
        'hero' => ['title' => 'Lunch', 'dark' => true],
        'dishes' => [['_id' => 'r1', 'name' => 'Soup', 'price' => 5]],
        'blocks' => [['id' => 'b1', 'type' => 'quote', 'values' => ['text' => 'Great', 'stars' => 5]]],
    ]]);

    $id = app(CreateTranslation::class)->handle($main->entry, 'id');
    expect($id->draft_data['hero'])->toBe(['title' => 'Lunch'])
        ->and($id->draft_data['dishes'][0])->not->toHaveKey('price')
        ->and($id->draft_data['blocks'][0]['values'])->toBe(['text' => 'Great']);

    // Shared values sent from another language are dropped; a row only it has keeps its own.
    app(SaveDraft::class)->handle($id, ['data' => [
        'hero' => ['title' => 'Makan siang', 'dark' => false],
        'dishes' => [['_id' => 'r1', 'name' => 'Sup', 'price' => 99], ['_id' => 'r2', 'name' => 'Teh', 'price' => 2]],
        'blocks' => [['id' => 'b1', 'type' => 'quote', 'values' => ['text' => 'Enak', 'stars' => 1]]],
    ]]);
    $id = $id->fresh() ?? $id;
    expect($id->draft_data['hero'])->toBe(['title' => 'Makan siang'])
        ->and($id->draft_data['dishes'][0])->not->toHaveKey('price')
        ->and($id->draft_data['dishes'][1]['price'])->toBe(2)
        ->and($id->draft_data['blocks'][0]['values'])->toBe(['text' => 'Enak']);

    // The main language's changes show in the other's rows and blocks, matched by id.
    app(SaveDraft::class)->handle($main->fresh() ?? $main, ['data' => [
        'hero' => ['title' => 'Lunch', 'dark' => false],
        'dishes' => [['_id' => 'r1', 'name' => 'Soup', 'price' => 6]],
        'blocks' => [['id' => 'b1', 'type' => 'quote', 'values' => ['text' => 'Great', 'stars' => 4]]],
    ]]);
    $complete = ($id->fresh() ?? $id)->completeData(draft: true);
    expect($complete['hero'])->toBe(['title' => 'Makan siang', 'dark' => false])
        ->and($complete['dishes'][0]['name'])->toBe('Sup')->and($complete['dishes'][0]['price'])->toBe(6)
        ->and($complete['dishes'][1]['price'])->toBe(2)
        ->and($complete['blocks'][0]['values'])->toBe(['text' => 'Enak', 'stars' => 4]);

    // The editor shows them read-only, with the main language's values.
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    actingAs(adminUser(Panel::ACCESS, 'cms.entries.view'));
    get(entryEditUrl($main->entry_id, 'id'))->assertInertia(fn (Assert $page) => $page
        ->where('fields.0.fields.1.shared', true)->missing('fields.0.fields.0.shared')
        ->where('fields.1.fields.1.shared', true)
        ->where('fields.2.blocks.0.fields.1.shared', true)
        ->where('values.data.dishes.0.price', 6));
});

it('dates a translation as its entry when first published', function () {
    $this->products->update(['dated' => true]);
    Carbon::setTestNow('2026-10-07 09:00');
    $main = app(PublishEntry::class)->handle($this->main);
    Carbon::setTestNow('2026-10-20 17:29');
    $id = app(CreateTranslation::class)->handle($this->main->entry, 'id');
    app(SaveDraft::class)->handle($id, ['title' => 'Kopi']);

    $id = app(PublishEntry::class)->handle($id->refresh());
    expect($id->published_at?->toDateTimeString())->toBe('2026-10-07 09:00:00');
    // Published again, it keeps its date; a date given wins.
    expect(app(PublishEntry::class)->handle($id)->published_at?->toDateTimeString())->toBe('2026-10-07 09:00:00')
        ->and(app(PublishEntry::class)->handle($id, now()->addDay())->published_at?->toDateTimeString())->toBe('2026-10-21 17:29:00');

    // The main language not published: now.
    $tea = app(CreateEntry::class)->handle(Collection::query()->findOrFail($this->products->id), ['title' => 'Tea', 'data' => ['intro' => 'Green', 'price' => 10]]);
    $teh = app(CreateTranslation::class)->handle($tea->entry, 'id');
    expect(app(PublishEntry::class)->handle($teh)->published_at?->toDateTimeString())->toBe('2026-10-20 17:29:00')
        ->and($main->published_at?->toDateTimeString())->toBe('2026-10-07 09:00:00');
    Carbon::setTestNow();
});

it('publishes another language when a block or row has a required shared field, as saving its draft does', function () {
    Fieldset::query()->create(['handle' => 'stats', 'title' => 'Stats', 'fields' => [
        ['handle' => 'label', 'type' => 'text'],
        ['handle' => 'source', 'type' => 'number', 'required' => true],
    ]]);
    Blueprint::query()->create(['handle' => 'report', 'title' => 'Report', 'fields' => [
        ['handle' => 'sections', 'type' => 'flexible', 'config' => ['blocks' => ['stats']]],
        ['handle' => 'years', 'type' => 'repeater', 'fields' => [['handle' => 'note', 'type' => 'text'], ['handle' => 'year', 'type' => 'number', 'required' => true]]],
    ]]);
    $reports = Collection::query()->create(['handle' => 'reports', 'title' => 'Reports', 'blueprint' => 'report']);
    $main = app(CreateEntry::class)->handle($reports, ['title' => 'Annual', 'data' => [
        'sections' => [['id' => 'b1', 'type' => 'stats', 'values' => ['label' => 'Staff', 'source' => 3]]],
        'years' => [['_id' => 'r1', 'note' => 'Good', 'year' => 2025]],
    ]]);
    $id = app(CreateTranslation::class)->handle($main->entry, 'id');
    app(SaveDraft::class)->handle($id, ['data' => [
        'sections' => [['id' => 'b1', 'type' => 'stats', 'values' => ['label' => 'Staf']]],
        'years' => [['_id' => 'r1', 'note' => 'Baik']],
    ]]);

    $published = app(PublishEntry::class)->handle($id->fresh() ?? $id);

    expect($published->isPublished())->toBeTrue()
        ->and($published->data['sections'][0]['values'])->toBe(['label' => 'Staf'])
        ->and($published->data['years'][0])->not->toHaveKey('year');
});
