<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia;
use Sunrice\Admin\Panel;
use Sunrice\Cms\Actions\Entries\CreateEntry;
use Sunrice\Cms\CmsPlugin;
use Sunrice\Cms\Models\Blueprint;
use Sunrice\Cms\Models\Collection;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\put;

it('keeps ordered list numbering after saving, reopening and publishing an entry', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    config(['sunrice-cms.locales' => ['en']]);
    Blueprint::query()->create(['handle' => 'article', 'title' => 'Article', 'fields' => [['handle' => 'body', 'type' => 'rich_text']]]);
    $collection = Collection::query()->create(['handle' => 'articles', 'title' => 'Articles', 'blueprint' => 'article', 'route' => '/articles/{slug}']);
    $translation = app(CreateEntry::class)->handle($collection, ['title' => 'Numbered List']);
    actingAs(adminUser(Panel::ACCESS, 'cms.entries.view', 'cms.entries.update', 'cms.entries.publish'));

    $url = "/admin/cms/entries/{$translation->entry_id}";
    $html = '<ol start="4" type="A"><li>Fourth<ol start="0"><li>Nested</li></ol></li></ol><ul start="3"><li>Unordered</li></ul>';
    $saved = '<ol start="4"><li>Fourth<ol start="0"><li>Nested</li></ol></li></ol><ul><li>Unordered</li></ul>';
    put($url, [
        'title' => 'Numbered List', 'data' => ['body' => $html], 'version' => $translation->version, 'publish' => true,
    ])->assertSessionHasNoErrors();

    expect($translation->refresh()->draft_data['body'])->toBe($saved)
        ->and($translation->data['body'])->toBe($saved);
    get("/admin/cms/collections/articles/entries/{$translation->entry_id}/edit")->assertOk()->assertInertia(
        fn (AssertableInertia $page) => $page->where('values.data.body', $saved),
    );
    get('/articles/numbered-list')->assertOk()->assertSee($saved, escape: false);
});
