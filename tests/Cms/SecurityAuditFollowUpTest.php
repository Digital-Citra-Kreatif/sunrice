<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Sunrice\Admin\Actions\Permissions\SyncPermissions;
use Sunrice\Admin\Ai\AiToken;
use Sunrice\Admin\Panel;
use Sunrice\Cms\Actions\Entries\CreateEntry;
use Sunrice\Cms\Actions\Entries\PublishEntry;
use Sunrice\Cms\Actions\Entries\SaveDraft;
use Sunrice\Cms\Actions\Terms\SaveTerm;
use Sunrice\Cms\Actions\Terms\SaveTermContent;
use Sunrice\Cms\CmsPlugin;
use Sunrice\Cms\Models\Blueprint;
use Sunrice\Cms\Models\Collection;
use Sunrice\Cms\Models\Entry;
use Sunrice\Cms\Models\Taxonomy;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;

beforeEach(function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    app(SyncPermissions::class)->handle();
});

/** Collections with a link field, an entry visitors can see, a draft they can't, and terms with and without pages. */
function linkTargets(): array
{
    Blueprint::query()->create(['handle' => 'post', 'title' => 'Post', 'fields' => [['handle' => 'cta', 'type' => 'link', 'label' => 'CTA']]]);
    $pages = Collection::query()->create(['handle' => 'pages', 'title' => 'Pages', 'blueprint' => 'post', 'route' => '/{slug}']);
    $private = Collection::query()->create(['handle' => 'private', 'title' => 'Private', 'blueprint' => 'post', 'route' => '/private/{slug}']);
    $blog = Collection::query()->create(['handle' => 'blog', 'title' => 'Blog', 'blueprint' => 'post', 'route' => '/blog/{slug}']);
    $about = app(PublishEntry::class)->handle(app(CreateEntry::class)->handle($pages, ['title' => 'About']));
    $draft = app(CreateEntry::class)->handle($private, ['title' => 'Unannounced']);
    $other = app(CreateEntry::class)->handle($private, ['title' => 'Also unannounced']);
    $topics = Taxonomy::query()->create(['handle' => 'topics', 'title' => 'Topics', 'route' => '/topics/{slug}']);
    $internal = Taxonomy::query()->create(['handle' => 'internal', 'title' => 'Internal']);

    return [
        'blog' => $blog,
        'about' => $about->entry_id,
        'draft' => $draft->entry_id,
        'other' => $other->entry_id,
        'topic' => app(SaveTerm::class)->handle($topics, ['title' => 'News'])->id,
        'internal' => app(SaveTerm::class)->handle($internal, ['title' => 'Roadmap'])->id,
    ];
}

it('lets an editor link to any page visitors can see, and to terms with pages, without seeing their collection', function () {
    $t = linkTargets();
    // May write in the blog only: not the pages, nor any terms.
    actingAs(adminUser(Panel::ACCESS, 'cms.entries.blog.view', 'cms.entries.blog.create', 'cms.entries.blog.update'));

    $create = fn (array $cta) => app(CreateEntry::class)->handle($t['blog'], ['title' => 'Post '.uniqid(), 'data' => ['cta' => $cta]]);

    expect($create(['type' => 'entry', 'entry_id' => $t['about']])->draft_data['cta']['entry_id'])->toBe($t['about'])
        ->and($create(['type' => 'term', 'term_id' => $t['topic']])->draft_data['cta']['term_id'])->toBe($t['topic'])
        // Not what visitors can't see: a draft, a term without pages.
        ->and(fn () => $create(['type' => 'entry', 'entry_id' => $t['draft']]))->toThrow(ValidationException::class, 'You do not have permission to link to that entry.')
        ->and(fn () => $create(['type' => 'term', 'term_id' => $t['internal']]))->toThrow(ValidationException::class, 'You do not have permission to link to that term.');
});

it('keeps links already saved in an entry when someone who can\'t see their target saves it', function () {
    $t = linkTargets();
    actingAs(adminUser(Panel::ACCESS, 'cms.entries.view', 'cms.entries.create', 'cms.entries.update', 'cms.terms.view'));
    $post = app(CreateEntry::class)->handle($t['blog'], ['title' => 'Launch', 'data' => ['cta' => ['type' => 'entry', 'entry_id' => $t['draft']]]]);
    $tagged = app(CreateEntry::class)->handle($t['blog'], ['title' => 'Roadmap post', 'data' => ['cta' => ['type' => 'term', 'term_id' => $t['internal']]]]);

    actingAs(adminUser(Panel::ACCESS, 'cms.entries.blog.view', 'cms.entries.blog.update', 'cms.entries.blog.publish'));

    // Changing the title (the link is merged in from what's stored), or sending the link back as it is: saved.
    $saved = app(SaveDraft::class)->handle($post, ['title' => 'Launch day']);
    expect($saved->draft_title)->toBe('Launch day')->and($saved->draft_data['cta']['entry_id'])->toBe($t['draft']);
    $saved = app(SaveDraft::class)->handle($saved->fresh(), ['title' => 'Launch day!', 'data' => ['cta' => ['type' => 'entry', 'entry_id' => $t['draft'], 'label' => 'Read on']]]);
    expect($saved->draft_data['cta']['label'])->toBe('Read on');
    expect(app(SaveDraft::class)->handle($tagged, ['title' => 'Roadmap, updated'])->draft_title)->toBe('Roadmap, updated');
    // Publishing keeps it too.
    expect(app(PublishEntry::class)->handle($saved->fresh())->data['cta']['entry_id'])->toBe($t['draft']);

    // Pointing it at another entry they can't see is checked.
    expect(fn () => app(SaveDraft::class)->handle($saved->fresh(), ['data' => ['cta' => ['type' => 'entry', 'entry_id' => $t['other']]]]))
        ->toThrow(ValidationException::class, 'You do not have permission to link to that entry.');
});

it('keeps only what Link fields hold, not a link-shaped value planted elsewhere in the content', function () {
    $t = linkTargets();
    Blueprint::query()->where('handle', 'post')->firstOrFail()->update(['fields' => [
        ['handle' => 'cta', 'type' => 'link', 'label' => 'CTA'],
        ['handle' => 'extra', 'type' => 'group', 'label' => 'Extra', 'config' => ['fields' => [['handle' => 'note', 'type' => 'text', 'label' => 'Note']]]],
    ]]);
    actingAs(adminUser(Panel::ACCESS, 'cms.entries.blog.view', 'cms.entries.blog.create', 'cms.entries.blog.update'));
    // A group keeps unknown keys: one shaped like a link to an entry they can't see.
    $post = app(CreateEntry::class)->handle($t['blog'], ['title' => 'Plant', 'data' => ['extra' => ['note' => 'x', 'z' => ['type' => 'entry', 'entry_id' => $t['draft']]]]]);

    expect(fn () => app(SaveDraft::class)->handle($post, ['data' => ['cta' => ['type' => 'entry', 'entry_id' => $t['draft']]]]))
        ->toThrow(ValidationException::class, 'You do not have permission to link to that entry.');
});

it('keeps links already saved in a term\'s fields', function () {
    $t = linkTargets();
    Blueprint::query()->create(['handle' => 'topic', 'title' => 'Topic', 'fields' => [['handle' => 'cta', 'type' => 'link', 'label' => 'CTA']]]);
    $topics = Taxonomy::query()->where('handle', 'topics')->firstOrFail();
    $topics->update(['blueprint' => 'topic']);
    actingAs(adminUser(Panel::ACCESS, 'cms.entries.view', 'cms.terms.view', 'cms.terms.update'));
    $term = app(SaveTerm::class)->handle($topics->fresh(), ['title' => 'Launches']);
    app(SaveTermContent::class)->handle($term, ['data' => ['cta' => ['type' => 'entry', 'entry_id' => $t['draft']]]]);

    actingAs(adminUser(Panel::ACCESS, 'cms.terms.view', 'cms.terms.update'));
    expect(app(SaveTermContent::class)->handle($term->fresh(), ['title' => 'Launches and news'])->data['cta']['entry_id'])->toBe($t['draft'])
        ->and(fn () => app(SaveTermContent::class)->handle($term->fresh(), ['data' => ['cta' => ['type' => 'entry', 'entry_id' => $t['other']]]]))
        ->toThrow(ValidationException::class);
});

it('shows authors who may delete only their own entries their own in the trash, to restore them', function () {
    Blueprint::query()->create(['handle' => 'post', 'title' => 'Post', 'fields' => []]);
    $blog = Collection::query()->create(['handle' => 'blog', 'title' => 'Blog', 'blueprint' => 'post', 'route' => '/blog/{slug}']);
    // The default author role's permissions.
    $author = adminUser(Panel::ACCESS, 'sunrice.ai.connect', 'cms.entries.view', 'cms.entries.create', 'cms.entries.update-own', 'cms.entries.delete-own', 'cms.entries.view-drafts');
    $editor = adminUser(Panel::ACCESS, 'cms.entries.view', 'cms.entries.create', 'cms.entries.delete');

    actingAs($editor);
    app(CreateEntry::class)->handle($blog, ['title' => 'Their trashed post'])->entry->delete();
    actingAs($author);
    $mine = app(CreateEntry::class)->handle($blog, ['title' => 'My trashed post'])->entry;
    $mine->delete();

    $list = get('/admin/cms/collections/blog/entries')->assertOk()->assertInertia(fn ($page) => $page->where('trashedCount', 1));
    $trash = get('/admin/cms/collections/blog/entries?status=trashed')->assertOk()
        ->assertInertia(fn ($page) => $page->where('query.status', 'trashed')->has('entries.data', 1)->where('entries.data.0.title', 'My trashed post'));
    expect((string) $trash->getContent())->not->toContain('Their trashed post');

    [, $token] = AiToken::issue((string) $author->id, 'Author');
    $listed = postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'cms_list_entries', 'arguments' => ['collection' => 'blog', 'trashed' => true]]], ['Authorization' => "Bearer {$token}"])
        ->assertOk()->json('result.content.0.text');
    expect($listed)->toBeString()->toContain('My trashed post')->not->toContain('Their trashed post');

    // And restore it.
    post("/admin/cms/entries/{$mine->id}/restore")->assertRedirect();
    expect(Entry::query()->whereKey($mine->id)->exists())->toBeTrue();

    // Whoever may delete any entry sees every one; whoever may delete none, none.
    actingAs($editor);
    get('/admin/cms/collections/blog/entries?status=trashed')->assertOk()->assertInertia(fn ($page) => $page->has('entries.data', 1)->where('entries.data.0.title', 'Their trashed post'));
    actingAs(adminUser(Panel::ACCESS, 'cms.entries.view'));
    get('/admin/cms/collections/blog/entries?status=trashed')->assertOk()->assertInertia(fn ($page) => $page->where('query.status', '')->where('trashedCount', 0));
});
