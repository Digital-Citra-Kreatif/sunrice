<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Spatie\Permission\Models\Role;
use Sunrice\Admin\Actions\Permissions\SyncPermissions;
use Sunrice\Admin\Actions\Settings\SaveSettings;
use Sunrice\Admin\Activity\Activity;
use Sunrice\Admin\Ai\AiToken;
use Sunrice\Admin\Ai\CodeBackups;
use Sunrice\Admin\Panel;
use Sunrice\Cms\Actions\Entries\CreateEntry;
use Sunrice\Cms\Actions\Entries\CreateTranslation;
use Sunrice\Cms\Actions\Entries\PublishEntry;
use Sunrice\Cms\Actions\Entries\SaveDraft;
use Sunrice\Cms\Actions\Forms\SubmitForm;
use Sunrice\Cms\Actions\Menus\SaveMenu;
use Sunrice\Cms\Actions\Terms\SaveTerm;
use Sunrice\Cms\CmsPlugin;
use Sunrice\Cms\Menus;
use Sunrice\Cms\Models\Blueprint;
use Sunrice\Cms\Models\Collection;
use Sunrice\Cms\Models\Entry;
use Sunrice\Cms\Models\EntryTranslation;
use Sunrice\Cms\Models\Form;
use Sunrice\Cms\Models\GlobalSet;
use Sunrice\Cms\Models\Menu;
use Sunrice\Cms\Models\Taxonomy;
use Sunrice\Cms\Settings\CodeSettings;
use Sunrice\Cms\Settings\SiteSettings;
use Sunrice\Cms\Site\Site;
use Sunrice\Cms\Support\Templates;
use Workbench\App\Models\User;

beforeEach(function () {
    config(['sunrice-cms.locales' => ['en', 'id']]);
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    app(SyncPermissions::class)->handle();
    Blueprint::query()->create(['handle' => 'post', 'title' => 'Post', 'fields' => [
        ['handle' => 'intro', 'type' => 'text', 'required' => true],
        ['handle' => 'tags', 'type' => 'terms', 'config' => ['taxonomy' => 'tags', 'multiple' => true]],
    ]]);
    $this->blog = Collection::query()->create(['handle' => 'blog', 'title' => 'Blog', 'blueprint' => 'post', 'route' => '/blog/{slug}']);
    $this->hello = app(CreateEntry::class)->handle($this->blog, ['title' => 'Hello', 'data' => ['intro' => 'Hi']]);
});

/** A token for a user with these permissions (and panel and AI access). */
function cmsAgent(array $permissions, bool $readOnly = false): string
{
    $role = Role::findOrCreate('agent-'.md5(implode(',', $permissions)), 'web')->givePermissionTo([Panel::ACCESS, 'sunrice.ai.connect', ...$permissions]);
    $user = User::query()->create(['name' => 'Rina', 'email' => uniqid().'@example.com', 'password' => 'x'])->assignRole($role);

    return AiToken::issue((string) $user->id, 'Claude', readOnly: $readOnly)[1];
}

/** Call a tool; the decoded JSON it returned, or the error text. */
function cmsTool(string $token, string $tool, array $arguments = []): array|string
{
    $response = test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]], ['Authorization' => "Bearer {$token}"]);
    $text = $response->json('result.content.0.text') ?? $response->json('error.message');

    return $response->json('result.isError') === true || $response->json('error') !== null ? (string) $text : json_decode((string) $text, true);
}

it('lists collections and entries, and reads an entry with its fields', function () {
    $token = cmsAgent(['cms.entries.view']);

    expect(cmsTool($token, 'cms_list_entries')['collections'][0])->toMatchArray(['handle' => 'blog', 'route' => '/blog/{slug}', 'entries' => 1]);

    $list = cmsTool($token, 'cms_list_entries', ['collection' => 'blog', 'search' => 'hel']);
    expect($list['total'])->toBe(1)
        ->and($list['entries'][0])->toMatchArray(['id' => $this->hello->entry_id, 'title' => 'Hello', 'status' => 'draft', 'languages' => ['en' => 'draft', 'id' => null]]);

    $entry = cmsTool($token, 'cms_get_entry', ['id' => $this->hello->entry_id]);
    expect($entry['values'])->toMatchArray(['title' => 'Hello', 'slug' => 'hello', 'data' => ['intro' => 'Hi', 'tags' => []]])
        ->and(array_column($entry['fields'], 'handle'))->toBe(['intro', 'tags'])
        ->and(cmsTool($token, 'cms_get_entry', ['collection' => 'blog'])['defaults'])->toHaveKey('intro')
        ->and(cmsTool($token, 'cms_get_entry', ['id' => 999]))->toContain('No such entry');
});

it('tells which translations are outdated', function () {
    $token = cmsAgent(['cms.entries.view']);
    app(CreateTranslation::class)->handle($this->hello->entry, 'id');
    app(SaveDraft::class)->handle($this->hello, ['title' => 'Hello again']);

    expect(cmsTool($token, 'cms_list_entries', ['collection' => 'blog'])['entries'][0])->toMatchArray(['outdated' => false, 'outdated_languages' => ['id']])
        ->and(cmsTool($token, 'cms_get_entry', ['id' => $this->hello->entry_id, 'locale' => 'id']))->toMatchArray(['locale' => 'id', 'outdated' => true]);
});

it('lists entries with their languages in as many queries for many entries as for a few', function () {
    $token = cmsAgent(['cms.entries.view']);
    $count = function () use ($token): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        cmsTool($token, 'cms_list_entries', ['collection' => 'blog']);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $add = function (string $title): void {
        $post = app(CreateEntry::class)->handle($this->blog, ['title' => $title, 'data' => ['intro' => 'Hi']]);
        app(CreateTranslation::class)->handle($post->entry, 'id');
        app(SaveDraft::class)->handle($post, ['title' => "{$title} again"]);
    };
    $add('First');
    $count(); // once, for what's loaded once per process
    $few = $count();
    foreach (['Second', 'Third', 'Fourth'] as $title) {
        $add($title);
    }

    expect($count())->toBe($few)
        ->and(cmsTool($token, 'cms_list_entries', ['collection' => 'blog'])['entries'])->each->toMatchArray(['outdated' => false]);
    expect(collect(cmsTool($token, 'cms_list_entries', ['collection' => 'blog'])['entries'])->where('title', 'Second again')->first())
        ->toMatchArray(['languages' => ['en' => 'draft', 'id' => 'draft'], 'outdated_languages' => ['id']]);
});

it('writes drafts and publishes them, as the editor does', function () {
    $token = cmsAgent(['cms.entries.view', 'cms.entries.create', 'cms.entries.update', 'cms.entries.publish', 'cms.terms.view', 'cms.terms.create', 'cms.terms.update', 'cms.terms.delete']);
    $tag = cmsTool($token, 'cms_save_term', ['taxonomy' => 'tags', 'title' => 'News']);
    expect($tag)->toContain('taxonomy');
    $tags = Taxonomy::query()->create(['handle' => 'tags', 'title' => 'Tags']);
    $tag = cmsTool($token, 'cms_save_term', ['taxonomy' => 'tags', 'title' => 'News']);
    expect(cmsTool($token, 'cms_list_terms', ['taxonomy' => 'tags'])['terms'][0])->toMatchArray(['id' => $tag['id'], 'translations' => ['en' => ['title' => 'News', 'slug' => 'news', 'url' => null, 'collection_urls' => []]]]);
    $tags->collections()->attach($this->blog, ['term_pages' => false, 'index_page' => false]);

    // The entry's own terms by taxonomy (a slug, or an id), and a terms field's value apart.
    expect(cmsTool($token, 'cms_get_entry', ['collection' => 'blog'])['taxonomies'])->toBe([['handle' => 'tags', 'title' => 'Tags', 'single' => false]])
        ->and(cmsTool($token, 'cms_save_entry', ['collection' => 'blog', 'title' => 'Nope', 'data' => ['intro' => 'x'], 'terms' => ['tags' => ['nothing']]]))->toContain('nothing isn\'t a term of Tags');
    $created = cmsTool($token, 'cms_save_entry', ['collection' => 'blog', 'title' => 'From the agent', 'data' => ['intro' => 'Written by AI', 'tags' => [$tag['id']]], 'terms' => ['tags' => ['news']], 'seo' => ['description' => 'Short']]);
    expect($created)->toMatchArray(['saved' => true, 'title' => 'From the agent', 'slug' => 'from-the-agent', 'status' => 'draft']);
    expect(cmsTool($token, 'cms_get_entry', ['id' => $created['id']]))->toMatchArray([
        'terms' => ['tags' => [['id' => $tag['id'], 'slug' => 'news', 'title' => 'News']]], 'live_terms' => ['tags' => []],
    ]);

    expect(cmsTool($token, 'cms_save_entry', ['id' => $created['id'], 'data' => ['intro' => '']]))->toContain('Intro');
    $saved = cmsTool($token, 'cms_save_entry', ['id' => $created['id'], 'data' => ['intro' => 'Better'], 'publish' => true]);
    expect($saved)->toMatchArray(['status' => 'published', 'url' => url('/blog/from-the-agent')]);

    $translation = EntryTranslation::query()->where('entry_id', $created['id'])->sole();
    expect($translation->data)->toMatchArray(['intro' => 'Better', 'tags' => [$tag['id']]])
        ->and($translation->data['seo']['description'])->toBe('Short')
        ->and($translation->entry->terms->pluck('id')->all())->toBe([$tag['id']]);
    // Taken off with [], published with the rest.
    cmsTool($token, 'cms_save_entry', ['id' => $created['id'], 'terms' => ['tags' => []], 'publish' => true]);
    expect($translation->entry->terms()->count())->toBe(0);
    expect(Activity::query()->where('subject_type', 'entry')->where('source', 'ai')->pluck('action')->all())->toContain('created', 'updated', 'published');
});

it('translates, schedules, unpublishes and trashes', function () {
    $token = cmsAgent(['cms.entries.view', 'cms.entries.create', 'cms.entries.update', 'cms.entries.publish', 'cms.entries.delete']);
    $id = $this->hello->entry_id;

    expect(cmsTool($token, 'cms_translate_entry', ['id' => $id, 'locale' => 'id']))->toMatchArray(['locale' => 'id', 'status' => 'draft']);
    cmsTool($token, 'cms_save_entry', ['id' => $id, 'locale' => 'id', 'title' => 'Halo', 'slug' => 'halo']);
    expect(cmsTool($token, 'cms_publish_entry', ['id' => $id, 'locale' => 'id']))->toMatchArray(['status' => 'published', 'url' => url('/id/blog/halo')]);
    expect(cmsTool($token, 'cms_publish_entry', ['id' => $id, 'published_at' => now()->addWeek()->toIso8601String()]))->toMatchArray(['status' => 'scheduled', 'locale' => 'en']);
    expect(cmsTool($token, 'cms_publish_entry', ['id' => $id, 'published_at' => 'whenever']))->toContain('published_at');
    expect(cmsTool($token, 'cms_unpublish_entry', ['id' => $id, 'locale' => 'id']))->toMatchArray(['status' => 'draft']);
    expect(cmsTool($token, 'cms_get_entry', ['id' => $id, 'locale' => 'fr']))->toContain('no fr translation');

    expect(cmsTool($token, 'cms_trash_entry', ['id' => $id]))->toBe(['trashed' => true, 'id' => $id])
        ->and(cmsTool($token, 'cms_list_entries', ['collection' => 'blog', 'trashed' => true])['total'])->toBe(1)
        ->and(cmsTool($token, 'cms_save_entry', ['id' => $id, 'title' => 'X']))->toContain('No such entry')
        ->and(cmsTool($token, 'cms_trash_entry', ['id' => $id, 'restore' => true]))->toBe(['restored' => true, 'id' => $id]);
});

it('checks permissions, and gives read-only tokens only the reading tools', function () {
    $viewer = cmsAgent(['cms.entries.view']);
    expect(cmsTool($viewer, 'cms_save_entry', ['collection' => 'blog', 'title' => 'X']))->toContain('permission to create entries')
        ->and(cmsTool($viewer, 'cms_save_entry', ['id' => $this->hello->entry_id, 'title' => 'X']))->toContain('permission to edit this entry')
        ->and(cmsTool($viewer, 'cms_publish_entry', ['id' => $this->hello->entry_id]))->toContain('permission to publish')
        ->and(cmsTool($viewer, 'cms_trash_entry', ['id' => $this->hello->entry_id]))->toContain('permission to trash')
        ->and(cmsTool($viewer, 'cms_get_globals'))->toContain('permission')
        ->and(cmsTool($viewer, 'cms_list_submissions'))->toContain('permission');
    expect(cmsTool(cmsAgent([]), 'cms_list_entries'))->toContain('permission to view entries');

    $readOnly = cmsAgent(['cms.entries.view', 'cms.entries.update'], readOnly: true);
    $tools = test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => "Bearer {$readOnly}"])->json('result.tools.*.name');
    expect($tools)->toContain('cms_list_entries', 'cms_get_entry', 'cms_list_terms', 'cms_get_globals', 'cms_list_submissions')
        ->not->toContain('cms_save_entry', 'cms_publish_entry', 'cms_trash_entry', 'cms_save_globals');
    expect(EntryTranslation::query()->find($this->hello->id)?->draft_title)->toBe('Hello');
});

it('reads and saves globals', function () {
    Blueprint::query()->create(['handle' => 'contact', 'title' => 'Contact', 'fields' => [['handle' => 'phone', 'type' => 'text']]]);
    GlobalSet::query()->create(['handle' => 'contact', 'title' => 'Contact', 'blueprint' => 'contact']);
    $token = cmsAgent(['cms.globals.view', 'cms.globals.update']);

    expect(cmsTool($token, 'cms_get_globals')['sets'][0]['handle'])->toBe('contact');
    expect(cmsTool($token, 'cms_save_globals', ['set' => 'contact', 'data' => ['phone' => '+62 21 555']]))->toMatchArray(['saved' => true, 'locale' => 'en'])
        ->and(cmsTool($token, 'cms_get_globals', ['set' => 'contact'])['values'])->toBe(['phone' => '+62 21 555']);
});

it('lets agents change a global set\'s handle and blueprint only with cms.globals.configure', function () {
    Blueprint::query()->create(['handle' => 'contact', 'title' => 'Contact', 'fields' => [['handle' => 'phone', 'type' => 'text']]]);
    Blueprint::query()->create(['handle' => 'footer', 'title' => 'Footer', 'fields' => [['handle' => 'note', 'type' => 'text']]]);
    $set = GlobalSet::query()->create(['handle' => 'contact', 'title' => 'Contact', 'blueprint' => 'contact']);
    $editor = cmsAgent(['cms.globals.view', 'cms.globals.update']);

    expect(cmsTool($editor, 'save_record', ['resource' => 'globals', 'id' => (string) $set->id, 'values' => ['handle' => 'footer']]))->toContain('permission')
        ->and(cmsTool($editor, 'save_record', ['resource' => 'globals', 'id' => (string) $set->id, 'values' => ['blueprint' => 'footer']]))->toContain('permission')
        ->and(cmsTool($editor, 'cms_save_globals', ['set' => 'contact', 'data' => ['phone' => '+62 21 555']]))->toMatchArray(['saved' => true])
        ->and($set->fresh())->handle->toBe('contact')->blueprint->toBe('contact');

    $developer = cmsAgent(['cms.globals.view', 'cms.globals.update', 'cms.globals.configure']);
    expect(cmsTool($developer, 'save_record', ['resource' => 'globals', 'id' => (string) $set->id, 'values' => ['handle' => 'site_contact', 'blueprint' => 'footer']]))->toMatchArray(['saved' => true])
        ->and($set->fresh())->handle->toBe('site_contact')->blueprint->toBe('footer');
});

it('lets agents change a menu\'s handle only with cms.menus.configure, its links with cms.menus.update', function () {
    $menu = Menu::query()->create(['handle' => 'main', 'title' => 'Main']);
    $editor = cmsAgent(['cms.menus.view', 'cms.menus.update']);

    expect(cmsTool($editor, 'save_record', ['resource' => 'menus', 'id' => (string) $menu->id, 'values' => ['handle' => 'footer']]))->toContain('permission')
        ->and(cmsTool($editor, 'save_record', ['resource' => 'menus', 'id' => (string) $menu->id, 'values' => ['title' => 'Top']]))->toContain('permission')
        ->and(cmsTool($editor, 'cms_save_menu', ['handle' => 'main', 'items' => [['url' => '/contact', 'labels' => ['en' => 'Contact']]]]))->toMatchArray(['saved' => true])
        ->and($menu->fresh())->handle->toBe('main')->title->toBe('Main');

    $developer = cmsAgent(['cms.menus.view', 'cms.menus.update', 'cms.menus.configure']);
    expect(cmsTool($developer, 'save_record', ['resource' => 'menus', 'id' => (string) $menu->id, 'values' => ['handle' => 'top', 'title' => 'Top']]))->toMatchArray(['saved' => true])
        ->and($menu->fresh())->handle->toBe('top')->title->toBe('Top');
});

it('lists form submissions', function () {
    Blueprint::query()->create(['handle' => 'contact', 'title' => 'Contact', 'fields' => [['handle' => 'name', 'type' => 'text', 'label' => 'Your name']]]);
    $form = Form::query()->create(['handle' => 'contact', 'title' => 'Contact', 'blueprint' => 'contact']);
    app(SubmitForm::class)->handle($form, ['name' => 'Ana']);
    $token = cmsAgent(['cms.submissions.view']);

    expect(cmsTool($token, 'cms_list_submissions')['forms'][0])->toMatchArray(['handle' => 'contact', 'submissions' => 1])
        ->and(cmsTool($token, 'cms_list_submissions', ['form' => 'contact'])['submissions'][0]['values'])->toBe(['Your name' => 'Ana']);
});

it('lists, shows and restores an entry\'s revisions', function () {
    $token = cmsAgent(['cms.entries.view', 'cms.entries.update', 'cms.entries.publish']);
    $id = $this->hello->entry_id;
    cmsTool($token, 'cms_publish_entry', ['id' => $id]);
    cmsTool($token, 'cms_save_entry', ['id' => $id, 'title' => 'Hello again', 'publish' => true]);

    $list = cmsTool($token, 'cms_entry_revisions', ['id' => $id]);
    expect(array_column($list['revisions'], 'title'))->toBe(['Hello again', 'Hello'])
        ->and($list['revisions'][0]['by'])->toBe('Rina');
    $first = $list['revisions'][1]['revision_id'];
    expect(cmsTool($token, 'cms_entry_revisions', ['action' => 'show', 'revision_id' => $first]))->toMatchArray(['title' => 'Hello', 'slug' => 'hello', 'data' => ['intro' => 'Hi', 'tags' => []]])
        ->and(cmsTool($token, 'cms_entry_revisions', ['action' => 'show']))->toContain('revision id')
        ->and(cmsTool($token, 'cms_entry_revisions', ['action' => 'show', 'revision_id' => 999]))->toContain('No such revision');

    expect(cmsTool(cmsAgent(['cms.entries.view']), 'cms_entry_revisions', ['action' => 'restore', 'revision_id' => $first]))->toContain('permission to edit this entry');
    expect(cmsTool($token, 'cms_entry_revisions', ['action' => 'restore', 'revision_id' => $first]))->toMatchArray(['restored' => true, 'title' => 'Hello', 'has_unpublished_changes' => true])
        ->and(Activity::query()->where('action', 'reverted')->sole()->source)->toBe('ai');
});

it('orders entries, terms and menu items', function () {
    $pages = Collection::query()->create(['handle' => 'pages', 'title' => 'Pages', 'blueprint' => 'post', 'route' => '/{slug}', 'ordered' => true]);
    $ids = collect(['A', 'B', 'C'])->map(fn (string $t) => app(CreateEntry::class)->handle($pages, ['title' => $t, 'data' => ['intro' => 'x']])->entry_id)->all();
    $editor = cmsAgent(['cms.entries.view', 'cms.entries.update', 'cms.terms.view', 'cms.terms.create', 'cms.terms.update', 'cms.terms.delete', 'cms.menus.view', 'cms.menus.update']);

    expect(cmsTool(cmsAgent(['cms.entries.view']), 'cms_reorder', ['type' => 'entries', 'in' => 'pages', 'ids' => [$ids[2]]]))->toContain('permission to order entries')
        ->and(cmsTool($editor, 'cms_reorder', ['type' => 'entries', 'in' => 'pages', 'ids' => [$ids[2], $ids[0]]]))->toBe(['saved' => true, 'changed' => true, 'order' => [$ids[2], $ids[0], $ids[1]]])
        // The order it already has: nothing changes, nothing is logged.
        ->and(cmsTool($editor, 'cms_reorder', ['type' => 'entries', 'in' => 'pages', 'ids' => [$ids[2]]]))->toBe(['saved' => true, 'changed' => false, 'order' => [$ids[2], $ids[0], $ids[1]]])
        ->and(cmsTool($editor, 'cms_reorder', ['type' => 'entries', 'in' => 'pages', 'ids' => [$ids[0], $ids[0]]]))->toContain('each entry id once')
        ->and(cmsTool($editor, 'cms_reorder', ['type' => 'entries', 'in' => 'pages', 'ids' => [$this->hello->entry_id]]))->toContain('Not entries of this collection')
        ->and(cmsTool($editor, 'cms_reorder', ['type' => 'entries', 'in' => 'blog', 'ids' => [$this->hello->entry_id]]))->toContain('Manual order')
        ->and(Activity::query()->where('action', 'reordered')->where('subject_type', 'collection')->count())->toBe(1);

    $tags = Taxonomy::query()->create(['handle' => 'tags', 'title' => 'Tags']);
    $terms = collect(['News', 'Tips'])->map(fn (string $t) => cmsTool($editor, 'cms_save_term', ['taxonomy' => 'tags', 'title' => $t])['id'])->all();
    expect(cmsTool($editor, 'cms_reorder', ['type' => 'terms', 'in' => 'tags', 'ids' => [$terms[1]]])['order'])->toBe([$terms[1], $terms[0]])
        ->and(cmsTool($editor, 'cms_reorder', ['type' => 'terms', 'in' => 'tags', 'ids' => [$terms[1], $terms[0]]])['changed'])->toBeFalse()
        ->and(cmsTool($editor, 'cms_reorder', ['type' => 'terms', 'in' => 'tags', 'ids' => [$terms[0]], 'parent_id' => $terms[1]]))->toContain('no parents');

    $menu = Menu::query()->create(['handle' => 'main', 'title' => 'Main']);
    app(SaveMenu::class)->handle($menu, [['url' => '/a', 'labels' => ['en' => 'A']], ['url' => '/b', 'labels' => ['en' => 'B']]]);
    $items = $menu->items()->pluck('id')->all();
    expect(cmsTool($editor, 'cms_reorder', ['type' => 'menu_items', 'in' => 'main', 'ids' => [$items[1], $items[0]]])['order'])->toBe([$items[1], $items[0]])
        ->and(array_column(app(Menus::class)->get('main', 'en'), 'label'))->toBe(['B', 'A'])
        ->and(cmsTool($editor, 'cms_reorder', ['type' => 'menu_items', 'in' => 'main', 'ids' => [$items[1]]])['changed'])->toBeFalse()
        ->and(Activity::query()->where('action', 'reordered')->count())->toBe(3);
});

it('reads and saves listing pages', function () {
    Blueprint::query()->create(['handle' => 'listing', 'title' => 'Listing', 'fields' => [['handle' => 'heading', 'type' => 'text'], ['handle' => 'count', 'type' => 'number', 'translatable' => false]]]);
    $token = cmsAgent(['cms.entries.view', 'cms.entries.update']);
    expect(cmsTool($token, 'cms_get_listing', ['collection' => 'blog']))->toContain('no listing page');
    $this->blog->update(['listing_route' => '/blog', 'listing_blueprint' => 'listing']);

    $listing = cmsTool($token, 'cms_get_listing', ['collection' => 'blog']);
    expect($listing)->toMatchArray(['url' => url('/blog'), 'version' => null])->and(array_column($listing['fields'], 'handle'))->toBe(['heading', 'count']);
    $saved = cmsTool($token, 'cms_save_listing', ['collection' => 'blog', 'data' => ['heading' => 'News', 'count' => 3]]);
    expect($saved['values'])->toBe(['heading' => 'News', 'count' => 3]);
    expect(cmsTool($token, 'cms_save_listing', ['collection' => 'blog', 'locale' => 'id', 'data' => ['heading' => 'Berita']])['values'])->toBe(['heading' => 'Berita', 'count' => 3])
        ->and(cmsTool($token, 'cms_save_listing', ['collection' => 'blog', 'data' => ['heading' => 'Old'], 'version' => $saved['version'] - 1]))->toContain('Someone else saved this')
        ->and(cmsTool(cmsAgent(['cms.entries.view']), 'cms_save_listing', ['collection' => 'blog', 'data' => []]))->toContain('permission to edit the listing page');
});

it('reads and saves taxonomy index pages, shared and a collection\'s', function () {
    Blueprint::query()->create(['handle' => 'tag-index', 'title' => 'Tag index', 'fields' => [['handle' => 'heading', 'type' => 'text'], ['handle' => 'count', 'type' => 'number', 'translatable' => false]]]);
    $tags = Taxonomy::query()->create(['handle' => 'tags', 'title' => 'Tags', 'index_blueprint' => 'tag-index']);
    $tags->collections()->attach($this->blog->id);
    $token = cmsAgent(['cms.terms.view', 'cms.terms.update']);

    expect(cmsTool($token, 'cms_get_listing', ['taxonomy' => 'tags']))->toContain('no shared index page')
        ->and(cmsTool($token, 'cms_get_listing', ['taxonomy' => 'nope']))->toContain('No such taxonomy')
        ->and(cmsTool($token, 'cms_get_listing', ['taxonomy' => 'tags', 'collection' => 'nope']))->toContain('doesn\'t group')
        ->and(cmsTool(cmsAgent(['cms.entries.view']), 'cms_get_listing', ['taxonomy' => 'tags', 'collection' => 'blog']))->toContain('permission to view terms of Tags');

    $index = cmsTool($token, 'cms_get_listing', ['taxonomy' => 'tags', 'collection' => 'blog']);
    expect($index)->toMatchArray(['taxonomy' => 'tags', 'collection' => 'blog', 'url' => url('/blog/tags'), 'index_blueprint' => 'tag-index', 'seo' => null, 'version' => null])
        ->and(array_column($index['fields'], 'handle'))->toBe(['heading', 'count']);
    $saved = cmsTool($token, 'cms_save_listing', ['taxonomy' => 'tags', 'collection' => 'blog', 'data' => ['heading' => 'Blog tags', 'count' => 3], 'seo' => ['title' => 'All the tags']]);
    expect($saved)->toMatchArray(['saved' => true, 'values' => ['heading' => 'Blog tags', 'count' => 3]])
        ->and($saved['seo'])->toMatchArray(['title' => 'All the tags'])
        ->and(cmsTool($token, 'cms_save_listing', ['taxonomy' => 'tags', 'collection' => 'blog', 'locale' => 'id', 'data' => ['heading' => 'Tag blog']])['values'])->toBe(['heading' => 'Tag blog', 'count' => 3])
        ->and(cmsTool($token, 'cms_save_listing', ['taxonomy' => 'tags', 'collection' => 'blog', 'data' => ['heading' => 'Old'], 'version' => $saved['version'] - 1]))->toContain('Someone else saved this')
        ->and(cmsTool(cmsAgent(['cms.terms.view']), 'cms_save_listing', ['taxonomy' => 'tags', 'collection' => 'blog', 'data' => []]))->toContain('permission to edit the index pages of Tags')
        ->and(cmsTool($token, 'cms_save_listing', ['data' => []]))->toContain('collection');

    // The shared index page, once on, has values of its own.
    $tags->update(['index_route' => '/tags']);
    expect(cmsTool($token, 'cms_get_listing', ['taxonomy' => 'tags']))->toMatchArray(['collection' => null, 'url' => url('/tags'), 'values' => ['heading' => null, 'count' => null]])
        ->and(cmsTool($token, 'cms_save_listing', ['taxonomy' => 'tags', 'data' => ['heading' => 'Every tag']])['values']['heading'])->toBe('Every tag')
        ->and(cmsTool($token, 'cms_get_listing', ['taxonomy' => 'tags', 'collection' => 'blog'])['values']['heading'])->toBe('Blog tags');

    $tags->collections()->updateExistingPivot($this->blog->id, ['index_page' => false]);
    expect(cmsTool($token, 'cms_get_listing', ['taxonomy' => 'tags', 'collection' => 'blog']))->toContain('switched off')
        ->and(cmsTool($token, 'cms_save_listing', ['taxonomy' => 'tags', 'collection' => 'blog', 'data' => []]))->toContain('switched off');
});

it('pages a big taxonomy\'s terms and searches them by title or slug, never cutting the list short', function () {
    $tags = Taxonomy::query()->create(['handle' => 'tags', 'title' => 'Tags']);
    $now = now();
    for ($i = 1; $i <= 501; $i++) {
        $id = DB::table('sunrice_terms')->insertGetId(['taxonomy_id' => $tags->id, 'sort_order' => $i, 'created_at' => $now, 'updated_at' => $now]);
        DB::table('sunrice_term_translations')->insert(['term_id' => $id, 'taxonomy_id' => $tags->id, 'locale' => 'en', 'title' => "Tag {$i}", 'slug' => "tag-{$i}", 'created_at' => $now, 'updated_at' => $now]);
    }
    $token = cmsAgent(['cms.terms.view']);

    $first = cmsTool($token, 'cms_list_terms', ['taxonomy' => 'tags']);
    expect($first)->toMatchArray(['total' => 501, 'page' => 1, 'last_page' => 2])->and($first['terms'])->toHaveCount(500)
        ->and(cmsTool($token, 'cms_list_terms', ['taxonomy' => 'tags', 'page' => 2])['terms'][0]['translations']['en']['title'])->toBe('Tag 501')
        ->and(array_map(fn (array $term): string => $term['translations']['en']['title'], cmsTool($token, 'cms_list_terms', ['taxonomy' => 'tags', 'search' => 'Tag 50'])['terms']))
        ->toBe(['Tag 50', 'Tag 500', 'Tag 501'])
        ->and(cmsTool($token, 'cms_list_terms', ['taxonomy' => 'tags', 'search' => 'tag-7'])['total'])->toBe(11);
});

it('lists taxonomies\' pages, and each term\'s URLs without a query per term', function () {
    $tags = Taxonomy::query()->create(['handle' => 'tags', 'title' => 'Tags', 'route' => '/topics/{slug}']);
    $tags->collections()->attach($this->blog->id);
    $news = app(SaveTerm::class)->handle($tags, ['title' => 'News']);
    $token = cmsAgent(['cms.terms.view']);

    expect(cmsTool($token, 'cms_list_terms')['taxonomies'][0])->toMatchArray([
        'id' => $tags->id, 'handle' => 'tags', 'shared_term_pages' => '/topics/{slug}', 'shared_index_page' => null,
        'collections' => [['id' => $this->blog->id, 'handle' => 'blog', 'term_pages' => '/blog/tags/{slug}', 'index_page' => '/blog/tags']],
    ]);
    $count = function () use ($token): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        cmsTool($token, 'cms_list_terms', ['taxonomy' => 'tags']);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    expect(cmsTool($token, 'cms_list_terms', ['taxonomy' => 'tags'])['terms'][0]['translations']['en'])->toBe([
        'title' => 'News', 'slug' => 'news', 'url' => url('/topics/news'), 'collection_urls' => ['blog' => url('/blog/tags/news')],
    ]);
    $one = $count();
    foreach (['Sport', 'Arts', 'Food'] as $title) {
        app(SaveTerm::class)->handle($tags, ['title' => $title]);
    }
    expect($count())->toBe($one);
});

it('reads and saves blueprints and fieldsets, with the field types', function () {
    expect(cmsTool(cmsAgent(['cms.entries.view']), 'cms_get_blueprint'))->toContain('permission to view blueprints');
    $token = cmsAgent(['cms.blueprints.view', 'cms.blueprints.create', 'cms.blueprints.update', 'cms.blueprints.delete', 'cms.fieldsets.view', 'cms.fieldsets.create', 'cms.fieldsets.update', 'cms.fieldsets.delete', 'cms.collections.view', 'cms.taxonomies.view']);

    expect(array_column(cmsTool($token, 'cms_field_types')['fieldTypes'], 'type'))->toContain('text', 'rich_text', 'media', 'terms')
        ->and(cmsTool($token, 'cms_get_blueprint')['blueprints'][0])->toBe(['handle' => 'post', 'title' => 'Post', 'fields' => 2, 'collections' => ['blog'], 'listing_pages' => [], 'taxonomies' => [], 'index_pages' => []])
        ->and(cmsTool($token, 'cms_get_blueprint', ['handle' => 'post'])['fields'][0])->toMatchArray(['handle' => 'intro', 'type' => 'text']);
    $this->blog->update(['listing_route' => '/blog', 'listing_blueprint' => 'post']);
    Taxonomy::query()->create(['handle' => 'tags', 'title' => 'Tags', 'blueprint' => 'post', 'index_blueprint' => 'post']);
    expect(cmsTool($token, 'cms_get_blueprint')['blueprints'][0])->toMatchArray(['collections' => ['blog'], 'listing_pages' => ['blog'], 'taxonomies' => ['tags'], 'index_pages' => ['tags']]);

    $saved = cmsTool($token, 'cms_save_blueprint', ['handle' => 'event', 'title' => 'Event', 'fields' => [['handle' => 'starts', 'type' => 'date', 'required' => true]]]);
    expect($saved)->toMatchArray(['saved' => true, 'created' => true, 'handle' => 'event'])
        ->and(cmsTool($token, 'cms_save_blueprint', ['handle' => 'event', 'fields' => [['handle' => 'starts', 'type' => 'nope']]]))->toContain('type')
        ->and(cmsTool($token, 'cms_save_blueprint', ['handle' => 'event', 'fields' => [['handle' => 'title', 'type' => 'text']]]))->toContain('used by the content')
        ->and(cmsTool($token, 'cms_save_blueprint', ['handle' => 'event', 'fields' => [['handle' => 'venue', 'type' => 'text']]]))->toMatchArray(['created' => false, 'title' => 'Event'])
        ->and(cmsTool($token, 'cms_save_blueprint', ['kind' => 'fieldset', 'handle' => 'hero', 'fields' => [['handle' => 'headline', 'type' => 'text']]]))->toMatchArray(['kind' => 'fieldset', 'title' => 'Hero'])
        ->and(cmsTool($token, 'cms_get_blueprint', ['kind' => 'fieldset'])['fieldsets'][0]['handle'])->toBe('hero')
        ->and(Activity::query()->where('subject_type', 'blueprint')->where('source', 'ai')->pluck('action')->all())->toBe(['created', 'updated']);
});

it('reads and saves menus', function () {
    Menu::query()->create(['handle' => 'main', 'title' => 'Main']);
    expect(cmsTool(cmsAgent(['cms.entries.view']), 'cms_get_menu'))->toContain('permission to view menus');
    $token = cmsAgent(['cms.menus.view', 'cms.menus.update']);
    app(PublishEntry::class)->handle($this->hello);

    $saved = cmsTool($token, 'cms_save_menu', ['handle' => 'main', 'items' => [
        ['entry_id' => $this->hello->entry_id, 'children' => [['url' => 'https://example.org', 'labels' => ['en' => 'Elsewhere'], 'new_tab' => true]]],
    ]]);
    expect($saved['items'][0])->toMatchArray(['entry_id' => $this->hello->entry_id, 'labels' => []])
        ->and($saved['items'][0]['children'][0])->toMatchArray(['url' => 'https://example.org', 'new_tab' => true]);
    $menu = cmsTool($token, 'cms_get_menu', ['handle' => 'main']);
    expect($menu['site'][0])->toMatchArray(['label' => 'Hello', 'url' => url('/blog/hello')])
        ->and(cmsTool($token, 'cms_save_menu', ['handle' => 'main', 'items' => $menu['items']])['items'][0]['children'][0]['labels'])->toBe(['en' => 'Elsewhere'])
        ->and(cmsTool($token, 'cms_save_menu', ['handle' => 'main', 'items' => [['url' => '/x']]]))->toContain('required')
        // A missing tree is refused, not taken for "clear the menu".
        ->and(cmsTool($token, 'cms_save_menu', ['handle' => 'main']))->toContain('items')
        ->and(Menu::query()->where('handle', 'main')->firstOrFail()->items()->count())->toBe(2)
        ->and(cmsTool($token, 'cms_save_menu', ['handle' => 'main', 'items' => [['url' => 'javascript:alert(1)', 'labels' => ['en' => 'X']]]]))->toContain('Use a web address')
        ->and(cmsTool($token, 'cms_get_menu')['menus'])->toBe([['handle' => 'main', 'title' => 'Main']]);

    // With the version cms_get_menu gave: a save over a newer one (the editor's, a reorder) is refused.
    $menu = cmsTool($token, 'cms_get_menu', ['handle' => 'main']);
    $stale = $menu['version'];
    $saved = cmsTool($token, 'cms_save_menu', ['handle' => 'main', 'items' => $menu['items'], 'version' => $stale]);
    expect($saved['version'])->toBe($stale + 1)
        ->and(cmsTool($token, 'cms_save_menu', ['handle' => 'main', 'items' => [], 'version' => $stale]))->toContain('Someone else saved this')
        ->and(Menu::query()->where('handle', 'main')->firstOrFail()->items()->count())->toBe(2);

    // A taxonomy's index pages (shared, a collection's) and a term's page in a collection.
    $tags = Taxonomy::query()->create(['handle' => 'tags', 'title' => 'Tags', 'index_route' => '/tags']);
    $tags->collections()->attach($this->blog->id);
    $news = app(SaveTerm::class)->handle($tags, ['title' => 'News']);
    $saved = cmsTool($token, 'cms_save_menu', ['handle' => 'main', 'items' => [
        ['taxonomy_id' => $tags->id], ['taxonomy_id' => $tags->id, 'collection_id' => $this->blog->id], ['term_id' => $news->id, 'collection_id' => $this->blog->id],
    ]]);
    expect($saved['items'][0])->toMatchArray(['taxonomy_id' => $tags->id])->not->toHaveKey('collection_id')
        ->and($saved['items'][1])->toMatchArray(['taxonomy_id' => $tags->id, 'collection_id' => $this->blog->id])
        ->and($saved['items'][2])->toMatchArray(['term_id' => $news->id, 'collection_id' => $this->blog->id])
        ->and(array_column(cmsTool($token, 'cms_get_menu', ['handle' => 'main'])['site'], 'url'))->toBe([url('/tags'), url('/blog/tags'), url('/blog/tags/news')]);
    $tags->update(['index_route' => null]);
    expect(cmsTool($token, 'cms_save_menu', ['handle' => 'main', 'items' => [['taxonomy_id' => $tags->id]]]))->toContain('switched off');
});

it('never deletes form submissions: a person does, in the admin', function () {
    Blueprint::query()->create(['handle' => 'contact', 'title' => 'Contact', 'fields' => [['handle' => 'name', 'type' => 'text']]]);
    $form = Form::query()->create(['handle' => 'contact', 'title' => 'Contact', 'blueprint' => 'contact']);
    $one = app(SubmitForm::class)->handle($form, ['name' => 'Ana']);
    $two = app(SubmitForm::class)->handle($form, ['name' => 'Budi']);

    expect(cmsTool(cmsAgent(['cms.submissions.view']), 'cms_delete_submissions', ['form' => 'contact', 'ids' => [$one->id]]))->toContain('permission to delete submissions');
    expect(cmsTool(cmsAgent(['cms.submissions.view', 'cms.submissions.delete']), 'cms_delete_submissions', ['form' => 'contact', 'ids' => [$one->id, 999]]))
        ->toBe('AI agents never delete permanently, so nothing was deleted. Submissions have no trash: a person can delete them in the admin (Forms → Contact → Submissions).')
        ->and($form->submissions()->pluck('id')->all())->toBe([$one->id, $two->id])
        ->and(Activity::query()->where('subject_type', 'submissions')->where('action', 'deleted')->exists())->toBeFalse();
});

it('duplicates and sets the homepage, but never deletes an entry permanently', function () {
    $token = cmsAgent(['cms.entries.view', 'cms.entries.create', 'cms.entries.delete']);
    $id = $this->hello->entry_id;

    $copy = cmsTool($token, 'cms_manage_entry', ['id' => $id, 'action' => 'duplicate']);
    expect($copy)->toMatchArray(['duplicated' => true, 'from' => $id, 'title' => 'Hello (copy)', 'status' => 'draft']);
    cmsTool($token, 'cms_trash_entry', ['id' => $copy['id']]);
    expect(cmsTool($token, 'cms_manage_entry', ['id' => $copy['id'], 'action' => 'delete']))->toBe('AI agents never delete permanently, so nothing was deleted. It stays in the trash, where it can be restored; a person can delete it for good in the admin.')
        ->and(Entry::withTrashed()->find($copy['id'])?->trashed())->toBeTrue();

    expect(cmsTool($token, 'cms_manage_entry', ['id' => $id, 'action' => 'set_homepage']))->toContain('permission to change the site settings');
    expect(cmsTool(cmsAgent(['cms.entries.view', 'cms.settings.site']), 'cms_manage_entry', ['id' => $id, 'action' => 'set_homepage']))->toMatchArray(['homepage' => true, 'id' => $id])
        ->and(app(SiteSettings::class)->homepage)->toBe($id)
        ->and(cmsTool($token, 'cms_manage_entry', ['id' => $id, 'action' => 'explode']))->toContain('action');
});

it('audits SEO page by page', function () {
    app(PublishEntry::class)->handle($this->hello);
    $other = app(CreateEntry::class)->handle($this->blog, ['title' => 'Hello', 'slug' => 'hello-two', 'data' => ['intro' => 'Hi'], 'seo' => ['description' => str_repeat('Words that describe the page. ', 3)]]);
    app(PublishEntry::class)->handle($other);
    $token = cmsAgent(['cms.entries.view']);

    $audit = cmsTool($token, 'cms_seo_audit');
    expect($audit)->toMatchArray(['locale' => 'en', 'checked' => 2, 'page' => 1, 'last_page' => 1, 'duplicate_titles' => [['title' => 'Hello', 'pages' => 2]], 'images_without_alt' => 0]);
    $hello = collect($audit['pages_with_issues'])->firstWhere('id', $this->hello->entry_id);
    expect(implode(' ', $hello['issues']))->toContain('meta title "Hello | Laravel" is short', 'No meta description', 'No share image', 'Thin content', 'Not live in id')
        ->and(implode(' ', collect($audit['pages_with_issues'])->firstWhere('id', $other->entry_id)['issues']))->not->toContain('No meta description');
    expect(cmsTool($token, 'cms_seo_audit', ['collection' => 'nope']))->toContain('No such collection')
        ->and(cmsTool($token, 'cms_seo_audit', ['locale' => 'id'])['checked'])->toBe(0);
});

it('audits the title the page\'s head shows: with the site name, and the homepage\'s', function () {
    app(PublishEntry::class)->handle($this->hello);
    app(SaveSettings::class)->handle(app(SiteSettings::class), ['name' => 'Lumina Estates Jakarta', 'homepage' => $this->hello->entry_id]);
    $token = cmsAgent(['cms.entries.view']);

    $home = collect(cmsTool($token, 'cms_seo_audit')['pages_with_issues'])->firstWhere('id', $this->hello->entry_id);
    // "Lumina Estates Jakarta" (22), not the entry's "Hello" (5).
    expect($home['meta_title'])->toBe('Lumina Estates Jakarta')
        ->and(implode(' ', $home['issues']))->toContain('"Lumina Estates Jakarta" is short (22 characters)')->toContain('fine for a page that is mostly a form');
});

it('renders on APP_URL, keeps developer tools out, and answers errors without file paths', function () {
    config(['app.url' => 'https://lumina.example:8200']);
    Route::get('where', fn () => url('/contact'));
    Route::get('boom', fn () => throw new RuntimeException('The template broke'));
    Route::get('_inertia/devtools/entries', fn () => 'every recorded request');
    $token = cmsAgent(['cms.entries.view'], readOnly: true);

    expect(cmsTool($token, 'cms_render_page', ['path' => '/where'])['html'])->toBe('https://lumina.example:8200/contact');
    $missing = cmsTool($token, 'cms_render_page', ['path' => '/nope']);
    expect($missing['status'])->toBe(404)->and($missing['error'])->toBeNull();
    $broken = cmsTool($token, 'cms_render_page', ['path' => '/boom']);
    expect($broken['status'])->toBe(500)->and($broken['error'])->toBe('Rendering failed (500).')->not->toContain('The template broke')->not->toContain('vendor/');
    expect(cmsTool($token, 'cms_render_page', ['path' => '/_inertia/devtools/entries']))->toContain('public pages')
        ->and(cmsTool($token, 'cms_render_page', ['path' => '/telescope/requests']))->toContain('public pages');
    // Encoded or roundabout spellings of the same paths (NEW-security-2).
    foreach (['/%5Finertia/devtools/entries', '/%255Finertia/devtools/entries', '/%61dmin', '/%61dmin/users', '/%2561dmin', '/A%64MIN', '/blog/../admin', '/./admin', '/blog/%2E%2E/admin', '/%6Dcp', '/\\admin'] as $path) {
        expect(cmsTool($token, 'cms_render_page', ['path' => $path]))->toBeString()->toContain('public pages');
    }
    expect(cmsTool($token, 'cms_render_page', ['path' => '/wh%65re'])['html'])->toBe('https://lumina.example:8200/contact');
});

it('renders public pages, not the panel', function () {
    app(PublishEntry::class)->handle($this->hello);
    $token = cmsAgent(['cms.entries.view']);

    $page = cmsTool($token, 'cms_render_page', ['path' => '/blog/hello']);
    expect($page)->toMatchArray(['status' => 200, 'error' => null, 'truncated' => false])->and($page['html'])->toContain('<h1>Hello</h1>');
    expect(cmsTool($token, 'cms_render_page', ['path' => '/blog/nope'])['status'])->toBe(404)
        ->and(cmsTool($token, 'cms_render_page', ['path' => '/admin/users']))->toContain('public pages')
        ->and(cmsTool($token, 'cms_render_page', ['path' => '/MCP']))->toContain('public pages')
        ->and(cmsTool($token, 'cms_render_page', ['path' => 'https://evil.test/']))->toContain('path')
        ->and(cmsTool($token, 'cms_render_page', ['path' => '//evil.test/']))->toContain('path');
    // The agent is still signed in afterwards.
    expect(cmsTool($token, 'cms_list_entries')['collections'][0]['handle'])->toBe('blog');
});

it('writes templates only for super admins when the site allows it, checked and backed up', function () {
    $views = storage_path('framework/testing/ai-views');
    File::deleteDirectory($views);
    File::ensureDirectoryExists($views);
    config(['view.paths' => [$views]]);
    View::addLocation($views);
    app(PublishEntry::class)->handle($this->hello);

    expect(cmsTool(cmsAgent(['cms.entries.view']), 'cms_get_template_guide'))->toContain('permission');
    $builder = cmsAgent(['cms.blueprints.view', 'cms.blueprints.create', 'cms.blueprints.update', 'cms.blueprints.delete', 'cms.fieldsets.view', 'cms.fieldsets.create', 'cms.fieldsets.update', 'cms.fieldsets.delete']);
    $guide = cmsTool($builder, 'cms_get_template_guide');
    expect($guide['guide'])->toContain('resources/views/cms')->toContain('Cms::toData(')
        ->and($guide['current']['collections']['blog']['entry_page']['uses'])->toBe('sunrice-cms::entry')
        ->and($guide['can_write'])->toBeFalse()
        ->and($guide['write_note'])->toContain('super admins')
        // Not offered to those who can't use it.
        ->and(cmsTool($builder, 'cms_write_template', ['path' => 'collections/blog/show.blade.php', 'content' => 'x']))->toContain('not found')
        ->and(cmsTool($builder, 'cms_read_template', ['path' => 'entry.blade.php', 'source' => 'default'])['content'])->toContain('x-sunrice-cms::seo');

    $role = SyncPermissions::superAdminRole();
    Role::findOrCreate($role, 'web');
    $admin = User::query()->create(['name' => 'Ada', 'email' => 'ada@example.com', 'password' => 'x'])->assignRole($role);
    [, $super] = AiToken::issue((string) $admin->id, 'Claude');
    $listed = fn () => test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => "Bearer {$super}"])->json('result.tools.*.name');
    // Switched off on this site: not listed, even to a super admin.
    expect($listed())->not->toContain('cms_write_template')
        ->and(cmsTool($super, 'cms_write_template', ['path' => 'collections/blog/show.blade.php', 'content' => 'x']))->toContain('not found');
    config(['sunrice-cms.ai.templates' => true]);
    expect($listed())->toContain('cms_write_template');

    expect(cmsTool($super, 'cms_write_template', ['path' => 'collections/blog/show.blade.php', 'content' => '@if($x) <p>']))->toContain('syntax error')
        ->and(cmsTool($super, 'cms_write_template', ['path' => '../evil.blade.php', 'content' => 'x']))->toContain('Give a path')
        ->and(cmsTool($super, 'cms_write_template', ['path' => 'blog.php', 'content' => 'x']))->toContain('Give a path')
        ->and(cmsTool($super, 'cms_read_template', ['path' => 'a/../../x.blade.php']))->toContain('Give a path')
        ->and(File::exists($views.'/cms/collections/blog/show.blade.php'))->toBeFalse();

    $file = CodeBackups::relative($views.'/cms/collections/blog/show.blade.php');
    $storage = storage_path();
    app()->useStoragePath(base_path('storage/ai-backups-test-'.uniqid())); // its own backups, also in parallel runs
    $created = cmsTool($super, 'cms_write_template', ['path' => 'collections/blog/show.blade.php', 'content' => '<h1 class="post">{{ $title }}</h1>']);
    expect($created)->toMatchArray(['saved' => true, 'created' => true, 'view' => 'cms.collections.blog.show'])
        ->and($created['backup'])->toMatch('#^storage/ai-backups-test-[a-z0-9]+/app/ai-backups/\d{8}-\d{6}-cms_write_template-[a-z0-9]{6}$#')
        ->and(json_decode(File::get(base_path($created['backup'].'/manifest.json')), true))->toMatchArray([
            'user' => ['id' => $admin->id, 'email' => 'ada@example.com'],
            'tool' => 'cms_write_template',
            'files' => [['path' => $file, 'action' => 'created', 'sha256' => null, 'size' => null]],
        ])
        ->and(cmsTool($super, 'cms_render_page', ['path' => '/blog/hello'])['html'])->toBe('<h1 class="post">Hello</h1>');
    $replaced = cmsTool($super, 'cms_write_template', ['path' => 'collections/blog/show.blade.php', 'content' => '<h2>{{ $title }}</h2>']);
    expect($replaced['created'])->toBeFalse()
        ->and($replaced['backup'])->not->toBe($created['backup'])
        ->and(File::get(base_path($replaced['backup'].'/'.$file)))->toBe('<h1 class="post">{{ $title }}</h1>')
        ->and(cmsTool($super, 'cms_read_template', ['path' => 'collections/blog/show.blade.php'])['content'])->toBe('<h2>{{ $title }}</h2>')
        ->and(cmsTool($super, 'cms_get_template_guide')['templates'][0])->toMatchArray(['path' => 'collections/blog/show.blade.php', 'view' => 'cms.collections.blog.show']);
    $deleted = cmsTool($super, 'cms_write_template', ['path' => 'collections/blog/show.blade.php', 'delete' => true]);
    expect($deleted)->toMatchArray(['moved_to_backups' => true])
        ->and(File::exists($views.'/cms/collections/blog/show.blade.php'))->toBeFalse()
        ->and(File::get(base_path($deleted['backup'].'/'.$file)))->toBe('<h2>{{ $title }}</h2>');

    // Undo the delete: the template is back, and what restore replaced (nothing) is recorded.
    $list = cmsTool($super, 'code_backups', ['action' => 'list'])['backups'];
    expect(array_column($list, 'tool'))->toBe(['cms_write_template', 'cms_write_template', 'cms_write_template'])
        ->and($list[0]['files'])->toBe(["deleted {$file}"]);
    $restored = cmsTool($super, 'code_backups', ['action' => 'restore', 'id' => basename($deleted['backup'])]);
    expect($restored)->toMatchArray(['restored' => [$file], 'removed' => []])
        ->and(File::get($views.'/cms/collections/blog/show.blade.php'))->toBe('<h2>{{ $title }}</h2>')
        ->and(json_decode(File::get(base_path($restored['backup'].'/manifest.json')), true))->toMatchArray(['tool' => 'code_backups', 'restores' => basename($deleted['backup']), 'files' => [['path' => $file, 'action' => 'created', 'sha256' => null, 'size' => null]]]);
    // Undo the first change: the file it created is moved to the backups again.
    expect(cmsTool($super, 'code_backups', ['action' => 'restore', 'id' => basename($created['backup'])]))->toMatchArray(['restored' => [], 'removed' => [$file]])
        ->and(File::exists($views.'/cms/collections/blog/show.blade.php'))->toBeFalse()
        ->and(count(cmsTool($super, 'code_backups', ['action' => 'list'])['backups']))->toBe(5);

    // A backup that would put broken Blade back is refused whole.
    $broken = app(CodeBackups::class)->backup('cms_write_template', [['path' => $file, 'action' => 'changed', 'before' => '@if($x) <p>']]);
    expect(cmsTool($super, 'code_backups', ['action' => 'restore', 'id' => basename($broken)]))->toContain('fails its check')
        ->and(File::exists($views.'/cms/collections/blog/show.blade.php'))->toBeFalse();

    // Others don't see template backups; read-only tokens see them but can't restore.
    expect(cmsTool(cmsAgent(['cms.entries.view']), 'code_backups', ['action' => 'list'])['backups'])->toBe([]);
    [, $reader] = AiToken::issue((string) $admin->id, 'Reader', readOnly: true);
    expect(cmsTool($reader, 'code_backups', ['action' => 'show', 'id' => basename($replaced['backup'])])['files'][0]['content'])->toBe('<h1 class="post">{{ $title }}</h1>')
        ->and(cmsTool($reader, 'code_backups', ['action' => 'restore', 'id' => basename($replaced['backup'])]))->toContain('read-only');

    // No backup, no change.
    config(['sunrice-cms.ai.templates' => true]);
    File::deleteDirectory(storage_path('app/ai-backups'));
    File::put(storage_path('app/ai-backups'), 'not a folder');
    expect(cmsTool($super, 'cms_write_template', ['path' => 'collections/blog/show.blade.php', 'content' => '<p>x</p>']))->toContain('Nothing was changed')
        ->and(File::exists($views.'/cms/collections/blog/show.blade.php'))->toBeFalse();
    File::delete(storage_path('app/ai-backups'));

    expect(Activity::query()->where('subject_type', 'template')->pluck('action')->all())->toBe(['created', 'updated', 'deleted', 'restored', 'removed'])
        ->and(Activity::query()->where('action', 'template changed')->count())->toBe(5);
    File::deleteDirectory($views);
    File::deleteDirectory(storage_path());
    app()->useStoragePath($storage);
});

it('gives read-only tokens the new reading tools only, and the CMS docs', function () {
    $readOnly = cmsAgent(['cms.entries.view', 'cms.blueprints.view', 'cms.blueprints.create', 'cms.blueprints.update', 'cms.blueprints.delete', 'cms.fieldsets.view', 'cms.fieldsets.create', 'cms.fieldsets.update', 'cms.fieldsets.delete', 'cms.menus.view', 'sunrice.docs.view'], readOnly: true);
    $tools = test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => "Bearer {$readOnly}"])->json('result.tools.*.name');
    expect($tools)->toContain('cms_get_listing', 'cms_get_blueprint', 'cms_field_types', 'cms_get_menu', 'cms_seo_audit', 'cms_render_page', 'cms_get_template_guide', 'cms_read_template')
        ->not->toContain('cms_entry_revisions', 'cms_reorder', 'cms_save_listing', 'cms_save_blueprint', 'cms_save_menu', 'cms_delete_submissions', 'cms_manage_entry', 'cms_write_template');
    expect(cmsTool($readOnly, 'cms_get_menu'))->toBe(['menus' => []]);

    $docs = collect(cmsTool($readOnly, 'read_docs')['sections'])->firstWhere('section', 'CMS');
    expect(array_column($docs['pages'], 'page'))->toContain('cms/site', 'cms/ai');
});

it('builds and renders addresses with a language\'s own URL pattern, and saves one', function () {
    app(PublishEntry::class)->handle($this->hello);
    $halo = app(PublishEntry::class)->handle(app(SaveDraft::class)->handle(app(CreateTranslation::class)->handle($this->hello->entry, 'id'), ['title' => 'Halo', 'slug' => 'halo', 'data' => ['intro' => 'Hai']]));
    $token = cmsAgent(['cms.entries.view', 'cms.collections.view', 'cms.collections.update']);

    $saved = cmsTool($token, 'save_record', ['resource' => 'collections', 'id' => (string) $this->blog->id, 'values' => ['title' => 'Blog', 'route_id' => '/artikel/{slug}']]);
    expect($saved)->toBeArray()->and(Collection::query()->find($this->blog->id)?->routes)->toBe(['id' => ['route' => '/artikel/{slug}']]);
    app()->forgetInstance(Site::class);

    expect(cmsTool($token, 'cms_list_entries')['collections'][0]['routes'])->toBe(['id' => ['route' => '/artikel/{slug}']])
        ->and(cmsTool($token, 'cms_get_entry', ['id' => $halo->entry_id, 'locale' => 'id'])['url'])->toBe(url('/id/artikel/halo'));
    $page = cmsTool($token, 'cms_render_page', ['path' => '/id/artikel/halo']);
    expect($page['status'])->toBe(200)->and($page['html'])->toContain('Halo');
    expect(cmsTool($token, 'cms_render_page', ['path' => '/id/blog/halo'])['status'])->toBe(301);
});

it('refuses an entry URL pattern that would put an entry at a listing page, from save_record too', function () {
    Collection::query()->create(['handle' => 'news', 'title' => 'News', 'blueprint' => 'post', 'route' => '/news/{slug}', 'listing_route' => '/hello']);
    $token = cmsAgent(['cms.collections.view', 'cms.collections.update']);

    // The draft "Hello" would be at /hello, News's listing page.
    expect(cmsTool($token, 'save_record', ['resource' => 'collections', 'id' => (string) $this->blog->id, 'values' => ['title' => 'Blog', 'route' => '/{slug}']]))
        ->toBeString()->toContain('With this URL pattern, "Hello" in Blog would be at /hello, which the News listing page has in English already.');
    expect(Collection::query()->find($this->blog->id)?->route)->toBe('/blog/{slug}')
        ->and(cmsTool($token, 'save_record', ['resource' => 'collections', 'id' => (string) $this->blog->id, 'values' => ['title' => 'Blog', 'route' => '/posts/{slug}']]))->toBeArray();
});

it('lists in the template guide the term pages of taxonomies whose terms have pages only in collections', function () {
    $tags = Taxonomy::query()->create(['handle' => 'tags', 'title' => 'Tags']);
    Taxonomy::query()->create(['handle' => 'labels', 'title' => 'Labels']);
    $tags->collections()->attach($this->blog->id);

    expect(array_keys(Templates::map()['taxonomies']))->toBe(['tags'])
        ->and(Templates::map()['taxonomies']['tags']['uses'])->toBe('sunrice-cms::term');
    $tags->collections()->updateExistingPivot($this->blog->id, ['term_pages' => false]);
    expect(Templates::map()['taxonomies'])->toBe([]);
});

it('saves and shows fields\' widths through the blueprint tools', function () {
    $token = cmsAgent(['cms.blueprints.view', 'cms.blueprints.create', 'cms.blueprints.update']);

    expect(cmsTool($token, 'cms_field_types')['widths'])->toBe([25, 33, 50, 66, 75, 100])
        ->and(cmsTool($token, 'cms_save_blueprint', ['handle' => 'event', 'fields' => [['handle' => 'starts', 'type' => 'date', 'width' => 40]]]))->toContain('The width must be one of 25, 33, 50, 66, 75, 100');
    $saved = cmsTool($token, 'cms_save_blueprint', ['handle' => 'event', 'title' => 'Event', 'fields' => [
        ['handle' => 'starts', 'type' => 'date', 'width' => 50],
        ['handle' => 'ends', 'type' => 'date', 'width' => 50],
        ['handle' => 'about', 'type' => 'textarea', 'width' => 100],
    ]]);
    $fields = cmsTool($token, 'cms_get_blueprint', ['handle' => 'event'])['fields'];

    expect($saved['fields'][0]['width'])->toBe(50)
        ->and(array_map(fn (array $field) => $field['width'] ?? 100, $fields))->toBe([50, 50, 100])
        ->and($fields[2])->not->toHaveKey('width');
});

it('saves and shows fields\' hints, placeholders, prefixes and suffixes through the blueprint tools', function () {
    $token = cmsAgent(['cms.blueprints.view', 'cms.blueprints.create', 'cms.blueprints.update']);

    $types = collect(cmsTool($token, 'cms_field_types')['fieldTypes'])->keyBy('type');
    expect(array_column($types['number']['settings'], 'handle'))->toContain('placeholder', 'prefix', 'suffix')
        ->and(cmsTool($token, 'cms_save_blueprint', ['handle' => 'house', 'fields' => [['handle' => 'price', 'type' => 'number', 'hint' => str_repeat('a', 101)]]]))->toContain('100 characters');
    cmsTool($token, 'cms_save_blueprint', ['handle' => 'house', 'title' => 'House', 'fields' => [
        ['handle' => 'price', 'type' => 'number', 'hint' => 'Before tax', 'hint_tooltip' => 'Without VAT.', 'config' => ['prefix' => 'Rp']],
        ['handle' => 'area', 'type' => 'number', 'config' => ['suffix' => 'm²', 'placeholder' => '120']],
        ['handle' => 'about', 'type' => 'textarea', 'hint' => ''],
    ]]);
    $fields = cmsTool($token, 'cms_get_blueprint', ['handle' => 'house'])['fields'];

    expect($fields[0])->toMatchArray(['hint' => 'Before tax', 'hint_tooltip' => 'Without VAT.', 'config' => ['prefix' => 'Rp']])
        ->and($fields[1]['config'])->toEqual(['placeholder' => '120', 'suffix' => 'm²'])
        ->and($fields[2])->not->toHaveKey('hint');
});

it('reads and changes Settings → SEO\'s structured data as the settings section "seo", checked and logged as the page does', function () {
    $token = cmsAgent(['cms.settings.site']);
    $info = cmsTool($token, 'get_panel_info');
    expect(collect($info['settings'])->firstWhere('key', 'seo'))->toBe(['key' => 'seo', 'label' => 'SEO']);

    $seo = cmsTool($token, 'get_settings', ['section' => 'seo']);
    expect($seo['section'])->toBe('seo')
        ->and(array_keys($seo['values']))->toBe(['structuredData', 'publisher', 'publisherName', 'publisherType', 'telephone', 'address', 'sameAs'])
        ->and(collect($seo['fields'])->pluck('name')->all())->toContain('publisherType', 'sameAs');

    expect(cmsTool($token, 'update_settings', ['section' => 'seo', 'values' => ['publisherType' => 'brewery!']]))->toContain('Not saved:')
        ->and(cmsTool($token, 'update_settings', ['section' => 'seo', 'values' => ['sameAs' => 'http://example.com']]))->toContain('Not saved:')
        // Only the section's fields: Settings → Site's stay as they are.
        ->and(cmsTool($token, 'update_settings', ['section' => 'seo', 'values' => ['publisherType' => 'Brewery', 'telephone' => '+62 21 555 0100', 'name' => 'Not this']]))
        ->toBe(['saved' => true, 'changed' => ['publisherType', 'telephone']]);
    $site = new SiteSettings;
    expect([$site->publisherType, $site->telephone, $site->name, $site->structuredData])->toBe(['Brewery', '+62 21 555 0100', '', true])
        ->and(Activity::query()->where('subject_type', 'settings')->latest('id')->first()?->properties['changed'] ?? null)->toBe(['publisherType', 'telephone']);
    // And Settings → Site no longer offers them.
    expect(array_keys(cmsTool($token, 'get_settings', ['section' => 'site'])['values']))->not->toContain('publisherType');

    // Behind cms.settings.site, as the page.
    $other = cmsAgent(['cms.settings.locales']);
    expect(collect(cmsTool($other, 'get_panel_info')['settings'])->pluck('key')->all())->not->toContain('seo')
        ->and(cmsTool($other, 'get_settings', ['section' => 'seo']))->toContain('No such settings section')
        ->and(cmsTool($other, 'update_settings', ['section' => 'seo', 'values' => ['telephone' => '1']]))->toContain('No such settings section');
});

it('writes the handle into a URL pattern saved with save_record', function () {
    $token = cmsAgent(['cms.collections.view', 'cms.collections.create', 'cms.collections.update']);

    expect(cmsTool($token, 'save_record', ['resource' => 'collections', 'values' => ['title' => 'Units', 'handle' => 'units', 'pages' => true, 'route' => '/{handle}/{slug}', 'route_id' => '/unit-{handle}/{slug}']]))->toMatchArray(['saved' => true]);
    $units = Collection::query()->where('handle', 'units')->firstOrFail();
    expect($units->route)->toBe('/units/{slug}')->and($units->ownRoute('id'))->toBe('/unit-units/{slug}');

    expect(cmsTool($token, 'save_record', ['resource' => 'collections', 'id' => (string) $this->blog->id, 'values' => ['route' => '/news/{handle}/{slug}']]))->toMatchArray(['saved' => true])
        ->and(Collection::query()->find($this->blog->id)?->route)->toBe('/news/blog/{slug}')
        ->and(cmsTool($token, 'save_record', ['resource' => 'collections', 'id' => (string) $this->blog->id, 'values' => ['route' => '/{slug}/{slug}']]))->toContain('{slug} can be in the URL only once.');
});

it('backs up the site code (head and body snippets) before an agent changes it', function () {
    $storage = storage_path();
    app()->useStoragePath(base_path('storage/ai-site-code-'.uniqid()));
    app(CodeSettings::class)->fill(['head' => '<script>old()</script>'])->save();
    $token = cmsAgent(['cms.settings.code']);

    $saved = cmsTool($token, 'update_settings', ['section' => 'code', 'values' => ['head' => '<script>new()</script>']]);
    expect($saved)->toMatchArray(['saved' => true, 'changed' => ['head']])
        ->and(File::get(base_path($saved['backup'].'/settings/code/head.html')))->toBe('<script>old()</script>');
    expect(cmsTool($token, 'code_backups', ['action' => 'restore', 'id' => basename($saved['backup'])]))->toMatchArray(['restored' => ['settings/code/head.html']])
        ->and((new CodeSettings)->head)->toBe('<script>old()</script>');

    File::deleteDirectory(storage_path());
    app()->useStoragePath($storage);
});
