<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\View;
use Illuminate\Validation\ValidationException;
use Spatie\ResponseCache\ResponseCache;
use Sunrice\Admin\Actions\Permissions\SyncPermissions;
use Sunrice\Admin\Ai\AiToken;
use Sunrice\Admin\Panel;
use Sunrice\Cms\Actions\Comments\PostComment;
use Sunrice\Cms\Actions\Comments\SetCommentStatus;
use Sunrice\Cms\Actions\Entries\CreateEntry;
use Sunrice\Cms\Actions\Entries\CreateTranslation;
use Sunrice\Cms\Actions\Entries\MachineTranslateEntry;
use Sunrice\Cms\Actions\Entries\PublishEntry;
use Sunrice\Cms\Actions\Menus\SaveMenu;
use Sunrice\Cms\Actions\Terms\SaveTerm;
use Sunrice\Cms\CmsPlugin;
use Sunrice\Cms\Fields\Field;
use Sunrice\Cms\Fields\Schema;
use Sunrice\Cms\Mail\CommentReplied;
use Sunrice\Cms\Models\Blueprint;
use Sunrice\Cms\Models\Collection;
use Sunrice\Cms\Models\Comment;
use Sunrice\Cms\Models\Form;
use Sunrice\Cms\Models\Menu;
use Sunrice\Cms\Models\Taxonomy;
use Sunrice\Cms\Settings\CodeSettings;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Laravel\post;
use function Pest\Laravel\postJson;
use function Pest\Laravel\put;

it('CMS-003: does not rewrite attacker-reflected placeholder literals or leak sentinel headers on cached pages', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    config([
        'sunrice-cms.site.csp.enabled' => true,
        'sunrice-cms.cache.pages' => true,
        'sunrice-cms.site.template_prefixes' => ['cms.', 'cached::'],
        'responsecache.debug.enabled' => true,
        'honeypot.enabled' => true,
        'honeypot.amount_of_seconds' => 3,
    ]);
    Blueprint::query()->create(['handle' => 'contact', 'title' => 'Contact', 'fields' => [['handle' => 'name', 'type' => 'text']]]);
    Form::query()->create(['handle' => 'contact', 'title' => 'Contact', 'blueprint' => 'contact']);
    View::addNamespace('cached', __DIR__.'/Fixtures/views');

    $blog = Collection::query()->create([
        'handle' => 'blog',
        'title' => 'Blog',
        'blueprint' => 'contact',
        'route' => '/blog/{slug}',
    ]);
    $cspEntry = app(CreateEntry::class)->handle($blog, [
        'title' => '__sunrice_csp_nonce__',
        'slug' => 'csp-marker',
    ]);
    app(PublishEntry::class)->handle($cspEntry);

    $forms = Collection::query()->create([
        'handle' => 'forms',
        'title' => 'Forms',
        'blueprint' => 'contact',
        'route' => '/forms-page/{slug}',
        'template' => 'cached::cms.with-form',
    ]);
    $honeypotEntry = app(CreateEntry::class)->handle($forms, [
        'title' => '__sunrice_honeypot_valid_from__ __sunrice_honeypot_name__',
        'slug' => 'honeypot-marker',
    ]);
    app(PublishEntry::class)->handle($honeypotEntry);

    app(CodeSettings::class)->fill(['head' => '<script>window.ok = true;</script>'])->save();
    app(ResponseCache::class)->clear();

    $cspMiss = get('/blog/csp-marker')->assertOk()->assertHeader('X-Cache-Status', 'MISS');
    $cspHit = get('/blog/csp-marker')->assertOk()->assertHeader('X-Cache-Status', 'HIT');

    foreach ([$cspMiss, $cspHit] as $response) {
        expect($response->headers->has('X-Sunrice-Csp-Placeholder'))->toBeFalse()
            ->and((string) $response->getContent())->toContain('<h1>__sunrice_csp_nonce__</h1>');
    }

    preg_match("/'nonce-([A-Za-z0-9]+)'/", (string) $cspHit->headers->get('Content-Security-Policy'), $nonceMatch);
    $hitNonce = $nonceMatch[1] ?? '';
    expect($hitNonce)->not->toBe('')
        ->and((string) $cspHit->getContent())->toContain('<script nonce="'.$hitNonce.'">window.ok = true;</script>');

    $hpMiss = get('/forms-page/honeypot-marker')->assertOk()->assertHeader('X-Cache-Status', 'MISS');
    $this->travelTo(now()->addSeconds(10));
    $hpHit = get('/forms-page/honeypot-marker')->assertOk()->assertHeader('X-Cache-Status', 'HIT');

    foreach ([$hpMiss, $hpHit] as $response) {
        expect($response->headers->has('X-Sunrice-Honeypot-Placeholder'))->toBeFalse()
            ->and((string) $response->getContent())->toContain('<h1>__sunrice_honeypot_valid_from__ __sunrice_honeypot_name__</h1>');
    }

    preg_match('/name="(my_name_[A-Za-z0-9]{16})"/', (string) $hpMiss->getContent(), $missName);
    preg_match('/name="(my_name_[A-Za-z0-9]{16})"/', (string) $hpHit->getContent(), $hitName);
    expect($missName[1] ?? null)->not->toBeNull()
        ->and($hitName[1] ?? null)->not->toBeNull()
        ->and($hitName[1])->not->toBe($missName[1]);
});

function cmsMcpTool(string $token, string $name, array $arguments = []): array|string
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

it('CMS-006: collapses leading slashes in SetSiteLocale redirects to prevent protocol-relative open redirects', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    config(['sunrice-cms.locales' => ['en', 'id']]);

    get('/en//evil.example/foo')
        ->assertStatus(301)
        ->assertHeader('Location', '/evil.example/foo');

    get('/en///evil.example/foo?a=1')
        ->assertStatus(301)
        ->assertHeader('Location', '/evil.example/foo?a=1');
});

it('CMS-007: scopes SaveMenu, MenuController, Link fields, and EntryList against unauthorized collections and taxonomies', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    app(SyncPermissions::class)->handle();

    $secrets = Taxonomy::query()->create(['handle' => 'secrets', 'title' => 'Secrets']);
    $secretTerm = app(SaveTerm::class)->handle($secrets, ['title' => 'Classified Term']);

    Blueprint::query()->create([
        'handle' => 'article',
        'title' => 'Article',
        'fields' => [
            ['handle' => 'ref_entry', 'type' => 'entries', 'label' => 'Ref Entry', 'config' => ['collections' => ['private'], 'multiple' => false]],
            ['handle' => 'ref_link', 'type' => 'link', 'label' => 'Ref Link'],
            ['handle' => 'ref_term', 'type' => 'terms', 'label' => 'Ref Term', 'config' => ['taxonomy' => 'secrets']],
        ],
    ]);

    $private = Collection::query()->create(['handle' => 'private', 'title' => 'Private', 'blueprint' => 'article', 'route' => '/private/{slug}']);
    $secretDraft = app(CreateEntry::class)->handle($private, ['title' => 'Top Secret Draft']);

    $public = Collection::query()->create(['handle' => 'public', 'title' => 'Public', 'blueprint' => 'article', 'route' => '/public/{slug}']);
    app(CreateEntry::class)->handle($public, [
        'title' => 'Public Story',
        'data' => [
            'ref_entry' => $secretDraft->entry_id,
            'ref_link' => ['type' => 'entry', 'entry_id' => $secretDraft->entry_id],
            'ref_term' => $secretTerm->id,
        ],
    ]);

    $menu = Menu::query()->create(['handle' => 'header', 'title' => 'Header']);
    app(SaveMenu::class)->handle($menu, [
        ['id' => 0, 'parent_id' => null, 'title' => 'Hidden Link', 'type' => 'entry', 'entry_id' => $secretDraft->entry_id, 'term_id' => null, 'url' => null, 'new_tab' => false],
    ]);
    $probeMenu = Menu::query()->create(['handle' => 'probe', 'title' => 'Probe']);

    // Menu editor with only cms.menus.view + cms.menus.update cannot bind unauthorized entry/term IDs or read hidden draft_title.
    $menuUser = adminUser(Panel::ACCESS, 'cms.menus.view', 'cms.menus.update');
    actingAs($menuUser);

    expect(fn () => app(SaveMenu::class)->handle($probeMenu, [
        ['id' => 0, 'parent_id' => null, 'title' => 'Probe', 'type' => 'entry', 'entry_id' => $secretDraft->entry_id, 'term_id' => null, 'url' => null, 'new_tab' => false],
    ], user: $menuUser))->toThrow(ValidationException::class);

    expect(fn () => app(SaveMenu::class)->handle($probeMenu, [
        ['id' => 0, 'parent_id' => null, 'title' => 'Probe Term', 'type' => 'term', 'entry_id' => null, 'term_id' => $secretTerm->id, 'url' => null, 'new_tab' => false],
    ], user: $menuUser))->toThrow(ValidationException::class);

    put("/admin/cms/menus/{$probeMenu->handle}/links", [
        'version' => $probeMenu->refresh()->version,
        'items' => [
            ['id' => 0, 'parent_id' => null, 'title' => 'Probe', 'type' => 'entry', 'entry_id' => $secretDraft->entry_id, 'term_id' => null, 'url' => null, 'new_tab' => false],
        ],
    ])->assertSessionHasErrors();

    $menuEdit = get("/admin/cms/menus/{$menu->handle}/links")->assertOk();
    expect(json_encode($menuEdit->getContent()))->not->toContain('Top Secret Draft');

    // Link field rejects binding unauthorized entry/term IDs for signed-in panel user.
    $linkSchema = Schema::make([new Field('cta', 'link', 'CTA')]);
    $entryData = ['cta' => ['type' => 'entry', 'entry_id' => $secretDraft->entry_id]];
    $termData = ['cta' => ['type' => 'term', 'term_id' => $secretTerm->id]];
    expect(fn () => Validator::make(['data' => $entryData], $linkSchema->rules($entryData))->validate())->toThrow(ValidationException::class)
        ->and(fn () => Validator::make(['data' => $termData], $linkSchema->rules($termData))->validate())->toThrow(ValidationException::class);

    // EntryList & CSV export for `public` redact unauthorized linked `private` entry title.
    $publicViewer = adminUser(Panel::ACCESS, 'cms.entries.public.view', 'cms.entries.public.export');
    actingAs($publicViewer);

    $index = get('/admin/cms/collections/public/entries')->assertOk();
    expect(json_encode($index->getContent()))->not->toContain('Top Secret Draft');

    $csv = get('/admin/cms/collections/public/entries/export')->assertOk()->streamedContent();
    expect($csv)->not->toContain('Top Secret Draft')
        // Taxonomy configured on the collection's own field is resolved, unrelated secret entry title stays masked.
        ->toContain('Classified Term');
});

it('CMS-007: batch-loads SaveMenu and Repeater Link validation targets in constant queries', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    app(SyncPermissions::class)->handle();

    $blog = Collection::query()->create(['handle' => 'blog', 'title' => 'Blog', 'route' => '/blog/{slug}']);
    $topics = Taxonomy::query()->create(['handle' => 'topics', 'title' => 'Topics', 'route' => '/topics/{slug}']);
    $entries = [];
    $terms = [];
    for ($i = 1; $i <= 5; $i++) {
        $entries[] = app(PublishEntry::class)->handle(app(CreateEntry::class)->handle($blog, ['title' => "Post {$i}"]));
        $terms[] = app(SaveTerm::class)->handle($topics, ['title' => "Topic {$i}"]);
    }

    $user = adminUser(Panel::ACCESS, 'cms.menus.view', 'cms.menus.update', 'cms.entries.blog.view', 'cms.terms.topics.view');
    actingAs($user);

    $menu = Menu::query()->create(['handle' => 'batch-menu', 'title' => 'Batch Menu']);
    $countMenuTargetQueries = function (array $items) use ($menu): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(SaveMenu::class)->handle($menu, $items);
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return count(array_filter($queries, fn (string $sql): bool => str_starts_with(strtolower(ltrim($sql)), 'select')
            && (str_contains($sql, 'sunrice_entries') || str_contains($sql, 'sunrice_terms'))));
    };

    $oneItemSet = [
        ['entry_id' => $entries[0]->entry_id, 'labels' => ['en' => 'E1']],
        ['term_id' => $terms[0]->id, 'labels' => ['en' => 'T1']],
    ];
    $manyItemSet = [];
    foreach ($entries as $i => $entry) {
        $manyItemSet[] = ['entry_id' => $entry->entry_id, 'labels' => ['en' => 'E'.($i + 1)]];
        $manyItemSet[] = ['term_id' => $terms[$i]->id, 'labels' => ['en' => 'T'.($i + 1)]];
    }

    $menuQueriesSmall = $countMenuTargetQueries($oneItemSet);
    $menuQueriesLarge = $countMenuTargetQueries($manyItemSet);
    expect($menuQueriesLarge)->toBe($menuQueriesSmall)->toBeLessThanOrEqual(4);

    $repeaterSchema = Schema::make([
        new Field('links', 'repeater', 'Links', fields: [new Field('item', 'link', 'Item')]),
    ]);
    $countSchemaTargetQueries = function (array $rows) use ($repeaterSchema): int {
        $data = ['links' => $rows];
        DB::flushQueryLog();
        DB::enableQueryLog();
        Validator::make(['data' => $data], $repeaterSchema->rules($data))->validate();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return count(array_filter($queries, fn (string $sql): bool => str_starts_with(strtolower(ltrim($sql)), 'select')
            && (str_contains($sql, 'sunrice_entries') || str_contains($sql, 'sunrice_terms'))));
    };

    $smallRows = [
        ['item' => ['type' => 'entry', 'entry_id' => $entries[0]->entry_id]],
        ['item' => ['type' => 'term', 'term_id' => $terms[0]->id]],
    ];
    $largeRows = [];
    foreach ($entries as $i => $entry) {
        $largeRows[] = ['item' => ['type' => 'entry', 'entry_id' => $entry->entry_id]];
        $largeRows[] = ['item' => ['type' => 'term', 'term_id' => $terms[$i]->id]];
    }

    $schemaQueriesSmall = $countSchemaTargetQueries($smallRows);
    $schemaQueriesLarge = $countSchemaTargetQueries($largeRows);
    expect($schemaQueriesLarge)->toBe($schemaQueriesSmall)->toBeLessThanOrEqual(4);
});

it('CMS-007: preserves already-bound soft-deleted menu targets while rejecting newly bound trashed targets', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    app(SyncPermissions::class)->handle();

    $blog = Collection::query()->create(['handle' => 'blog', 'title' => 'Blog', 'route' => '/blog/{slug}']);
    $topics = Taxonomy::query()->create(['handle' => 'topics', 'title' => 'Topics', 'route' => '/topics/{slug}']);

    $keptEntry = app(PublishEntry::class)->handle(app(CreateEntry::class)->handle($blog, ['title' => 'Kept Post']));
    $extraTrashedEntry = app(PublishEntry::class)->handle(app(CreateEntry::class)->handle($blog, ['title' => 'Other Trashed Post']));
    $keptTerm = app(SaveTerm::class)->handle($topics, ['title' => 'Kept Topic']);
    $extraTrashedTerm = app(SaveTerm::class)->handle($topics, ['title' => 'Other Trashed Topic']);

    $editor = adminUser(Panel::ACCESS, 'cms.menus.view', 'cms.menus.update');
    actingAs($editor);

    $menu = Menu::query()->create(['handle' => 'soft-delete-menu', 'title' => 'Main']);
    app(SaveMenu::class)->handle($menu, [
        ['entry_id' => $keptEntry->entry_id, 'labels' => ['en' => 'Kept Post']],
        ['term_id' => $keptTerm->id, 'labels' => ['en' => 'Kept Topic']],
    ], user: $editor);

    $keptEntry->entry->delete();
    $extraTrashedEntry->entry->delete();
    $keptTerm->delete();
    $extraTrashedTerm->delete();

    app(SaveMenu::class)->handle($menu->fresh() ?? $menu, [
        ['entry_id' => $keptEntry->entry_id, 'labels' => ['en' => 'Kept Post']],
        ['term_id' => $keptTerm->id, 'labels' => ['en' => 'Kept Topic']],
        ['url' => '/contact', 'labels' => ['en' => 'Contact']],
    ], user: $editor);

    $saved = $menu->fresh()?->items()->orderBy('sort_order')->get();
    expect($saved)->toHaveCount(3)
        ->and($saved[0]->entry_id)->toBe($keptEntry->entry_id)
        ->and($saved[1]->term_id)->toBe($keptTerm->id)
        ->and($saved[2]->url)->toBe('/contact');

    expect(fn () => app(SaveMenu::class)->handle($menu->fresh() ?? $menu, [
        ['entry_id' => $extraTrashedEntry->entry_id, 'labels' => ['en' => 'Trashed Post']],
    ], user: $editor))->toThrow(ValidationException::class)
        ->and(fn () => app(SaveMenu::class)->handle($menu->fresh() ?? $menu, [
            ['term_id' => $extraTrashedTerm->id, 'labels' => ['en' => 'Trashed Topic']],
        ], user: $editor))->toThrow(ValidationException::class);
});

it('CMS-008: enforces scoped permissions on cms_list_terms, cms_save_blueprint, and cms_get_blueprint', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    app(SyncPermissions::class)->handle();

    $publicTax = Taxonomy::query()->create(['handle' => 'topics', 'title' => 'Topics']);
    app(SaveTerm::class)->handle($publicTax, ['title' => 'Open Topic']);
    $secretTax = Taxonomy::query()->create(['handle' => 'secret_tags', 'title' => 'Secret Tags']);
    app(SaveTerm::class)->handle($secretTax, ['title' => 'Secret Tag']);

    Blueprint::query()->create(['handle' => 'shared', 'title' => 'Shared', 'fields' => [['handle' => 'title_extra', 'type' => 'text']]]);
    $pub = Collection::query()->create(['handle' => 'blog', 'title' => 'Blog', 'blueprint' => 'shared', 'route' => '/blog/{slug}']);
    $pub->taxonomies()->attach($publicTax);
    Collection::query()->create(['handle' => 'private', 'title' => 'Private', 'blueprint' => 'shared', 'route' => '/private/{slug}']);

    $noTermsUser = adminUser(Panel::ACCESS, 'sunrice.ai.connect', 'cms.entries.blog.view', 'cms.blueprints.view', 'cms.blueprints.create');
    [, $token] = AiToken::issue((string) $noTermsUser->id, 'Agent');

    $termsList = cmsMcpTool($token, 'cms_list_terms');
    expect(json_encode($termsList))->toContain('Topics')->not->toContain('Secret Tags');

    // Has cms.blueprints.create but NOT cms.blueprints.update -> can create new, cannot overwrite `shared`.
    $created = cmsMcpTool($token, 'cms_save_blueprint', ['handle' => 'custom_bp', 'title' => 'Custom', 'fields' => [['handle' => 'k', 'type' => 'text']]]);
    expect($created)->toHaveKey('saved', true);
    expect(cmsMcpTool($token, 'cms_save_blueprint', ['handle' => 'shared', 'title' => 'Hijack', 'fields' => []]))->toContain('permission');

    // GetBlueprint hides `Private` collection from used_by unless viewable.
    $bp = cmsMcpTool($token, 'cms_get_blueprint');
    expect(json_encode($bp))->toContain('blog')->not->toContain('private');
});

it('CMS-010: requires delete permission for trashed entries, terms, comments, and MCP trashed lookups', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    app(SyncPermissions::class)->handle();

    Blueprint::query()->create(['handle' => 'post', 'title' => 'Post', 'fields' => []]);
    $blog = Collection::query()->create(['handle' => 'blog', 'title' => 'Blog', 'blueprint' => 'post', 'route' => '/blog/{slug}', 'comments' => true]);
    $live = app(CreateEntry::class)->handle($blog, ['title' => 'Visible Post']);
    app(PublishEntry::class)->handle($live);
    $trashedEntry = app(CreateEntry::class)->handle($blog, ['title' => 'Hidden Trashed Post']);
    $trashedEntry->entry->delete();

    $topics = Taxonomy::query()->create(['handle' => 'topics', 'title' => 'Topics']);
    $trashedTerm = app(SaveTerm::class)->handle($topics, ['title' => 'Hidden Trashed Term']);
    $trashedTerm->delete();

    $comment = app(PostComment::class)->handle($live->entry, ['author_name' => 'A', 'author_email' => 'a@example.com', 'body' => 'Trashed Secret Comment'], null, 'en');
    $comment->delete();

    $noDelete = adminUser(Panel::ACCESS, 'sunrice.ai.connect', 'cms.entries.view', 'cms.entries.export', 'cms.terms.view', 'cms.comments.view');
    [, $token] = AiToken::issue((string) $noDelete->id, 'Viewer');
    actingAs($noDelete);

    $entriesRes = get('/admin/cms/collections/blog/entries?status=trashed')->assertOk();
    expect(json_encode($entriesRes->getContent()))->not->toContain('Hidden Trashed Post');
    expect(get('/admin/cms/collections/blog/entries/export?status=trashed')->assertOk()->streamedContent())
        ->not->toContain('Hidden Trashed Post');

    expect(cmsMcpTool($token, 'cms_list_entries', ['collection' => 'blog', 'status' => 'trashed']))->not->toContain('Hidden Trashed Post')
        ->and(cmsMcpTool($token, 'cms_get_entry', ['id' => $trashedEntry->entry_id]))->toStartWith('No such entry.');

    $termsRes = get('/admin/cms/taxonomies/topics/terms?status=trashed')->assertOk();
    expect(json_encode($termsRes->getContent()))->not->toContain('Hidden Trashed Term');

    $commentsRes = get('/admin/cms/comments?status=trashed')->assertOk();
    expect(json_encode($commentsRes->getContent()))->not->toContain('Trashed Secret Comment');
});

it('CMS-013: masks unauthorized collection titles across all 6 CMS MCP entry tools', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    app(SyncPermissions::class)->handle();

    Blueprint::query()->create(['handle' => 'doc', 'title' => 'Doc', 'fields' => []]);
    Collection::query()->create(['handle' => 'blog', 'title' => 'Public Blog', 'blueprint' => 'doc', 'route' => '/blog/{slug}']);
    $classified = Collection::query()->create(['handle' => 'classified', 'title' => 'Classified Vault', 'blueprint' => 'doc', 'route' => '/classified/{slug}']);
    $secret = app(CreateEntry::class)->handle($classified, ['title' => 'Secret File']);

    $blogOnly = adminUser(
        Panel::ACCESS,
        'sunrice.ai.connect',
        'cms.entries.blog.view',
        'cms.entries.blog.create',
        'cms.entries.blog.update',
        'cms.entries.blog.publish',
        'cms.entries.blog.delete',
        'cms.entries.translate',
    );
    [, $token] = AiToken::issue((string) $blogOnly->id, 'BlogAgent');

    $calls = [
        ['cms_get_entry', ['id' => $secret->entry_id]],
        ['cms_save_entry', ['id' => $secret->entry_id, 'title' => 'Tamper']],
        ['cms_publish_entry', ['id' => $secret->entry_id]],
        ['cms_unpublish_entry', ['id' => $secret->entry_id]],
        ['cms_entry_revisions', ['id' => $secret->entry_id]],
        ['cms_translate_entry', ['id' => $secret->entry_id, 'locale' => 'id']],
    ];

    foreach ($calls as [$tool, $args]) {
        $result = cmsMcpTool($token, $tool, $args);
        expect(is_string($result) ? $result : json_encode($result))
            ->toStartWith('No such entry.')
            ->not->toContain('Classified Vault');
    }
});

it('CMS-016: restricts cms_render_page permissions, isolates auth during render, and redacts raw errors', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    app(SyncPermissions::class)->handle();
    config(['sunrice-cms.site.template_prefixes' => ['cms.', 'cached::']]);
    View::addNamespace('cached', __DIR__.'/Fixtures/views');

    $noCms = adminUser(Panel::ACCESS, 'sunrice.ai.connect');
    [, $bareToken] = AiToken::issue((string) $noCms->id, 'Bare');
    expect(cmsMcpTool($bareToken, 'cms_render_page', ['path' => '/']))->toContain('permission');

    Route::get('/auth-check', fn () => response(auth()->check() ? 'AUTH_LEAKED' : 'GUEST_ONLY'));
    Route::get('/explode', fn () => throw new RuntimeException('DB_SECRET_DSN_LEAK'));

    $cmsViewer = adminUser(Panel::ACCESS, 'sunrice.ai.connect', 'cms.entries.view');
    [, $cmsToken] = AiToken::issue((string) $cmsViewer->id, 'Viewer');

    $ok = cmsMcpTool($cmsToken, 'cms_render_page', ['path' => '/auth-check']);
    expect($ok['status'] ?? null)->toBe(200)
        ->and($ok['html'] ?? '')->toBe('GUEST_ONLY');

    // Token user remains usable after isolated render.
    expect(cmsMcpTool($cmsToken, 'cms_list_entries'))->toHaveKey('collections');

    $err = cmsMcpTool($cmsToken, 'cms_render_page', ['path' => '/explode']);
    expect($err['status'] ?? null)->toBe(500)
        ->and($err['error'] ?? null)->toBe('Rendering failed (500).')
        ->and(json_encode($err))->not->toContain('DB_SECRET_DSN_LEAK');
});

it('CMS-017: locks concurrent MachineTranslateEntry runs and throttles HTTP & MCP machine translation', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    app(SyncPermissions::class)->handle();
    config([
        'sunrice-cms.locales' => ['en', 'id'],
        'sunrice-cms.translation.driver' => 'gemini',
        'sunrice-cms.translation.gemini_key' => 'test-key',
        'sunrice-cms.translation.requests_per_minute' => 2,
    ]);
    Http::fake(['generativelanguage.googleapis.com/*' => function (Illuminate\Http\Client\Request $request) {
        $texts = json_decode((string) data_get($request->data(), 'contents.0.parts.0.text'), true);
        $answer = array_map(fn (string $text): string => 'ID: '.$text, is_array($texts) ? $texts : []);

        return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($answer, JSON_FORCE_OBJECT)]]]]]]);
    }]);

    Blueprint::query()->create(['handle' => 'post', 'title' => 'Post', 'fields' => []]);
    $blog = Collection::query()->create(['handle' => 'blog', 'title' => 'Blog', 'blueprint' => 'post', 'route' => '/blog/{slug}']);
    $en = app(CreateEntry::class)->handle($blog, ['title' => 'Hello Coffee']);
    $id = app(CreateTranslation::class)->handle($en->entry, 'id');

    $held = Cache::lock('sunrice:translate:'.$id->id, 120);
    expect($held->get())->toBeTrue();
    try {
        expect(fn () => app(MachineTranslateEntry::class)->handle($id))
            ->toThrow(ValidationException::class);
    } finally {
        $held->release();
    }

    $user = adminUser(Panel::ACCESS, 'sunrice.ai.connect', 'cms.entries.view', 'cms.entries.update');
    [, $token] = AiToken::issue((string) $user->id, 'Translator');
    actingAs($user);

    post("/admin/cms/entries/{$en->entry_id}/translations/id/translate")->assertRedirect();
    post("/admin/cms/entries/{$en->entry_id}/translations/id/translate")->assertRedirect();
    post("/admin/cms/entries/{$en->entry_id}/translations/id/translate")->assertTooManyRequests();

    // MCP cms_translate_entry machine calls also enforce requests_per_minute.
    expect(cmsMcpTool($token, 'cms_translate_entry', ['id' => $en->entry_id, 'locale' => 'id', 'machine' => true]))->toHaveKey('added', false)
        ->and(cmsMcpTool($token, 'cms_translate_entry', ['id' => $en->entry_id, 'locale' => 'id', 'machine' => true]))->toHaveKey('added', false)
        ->and(cmsMcpTool($token, 'cms_translate_entry', ['id' => $en->entry_id, 'locale' => 'id', 'machine' => true]))->toContain('Too many translation requests');
});

it('CMS-020: CommentReplied builds its signed unsubscribe URL from APP_URL even under a spoofed Host header', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    Blueprint::query()->create(['handle' => 'post', 'title' => 'Post', 'fields' => []]);
    $blog = Collection::query()->create(['handle' => 'blog', 'title' => 'Blog', 'blueprint' => 'post', 'route' => '/blog/{slug}', 'comments' => true]);
    $entry = app(PublishEntry::class)->handle(app(CreateEntry::class)->handle($blog, ['title' => 'Host Check']));

    $parent = app(PostComment::class)->handle($entry->entry, ['author_name' => 'Rina', 'author_email' => 'rina@example.com', 'notify_replies' => true, 'body' => 'Question'], null, 'en');
    app(SetCommentStatus::class)->handle($parent, Comment::APPROVED);
    $reply = app(PostComment::class)->handle($entry->entry, ['author_name' => 'Budi', 'author_email' => 'budi@example.com', 'parent_id' => $parent->id, 'body' => 'Answer'], null, 'en');

    config(['app.url' => 'https://cms.example']);
    app()->instance('request', Request::create('http://evil.example/comments', 'POST', server: ['HTTP_HOST' => 'evil.example']));

    $with = (new CommentReplied($reply))->content()->with;
    expect($with['unsubscribe'])->toStartWith('https://cms.example/')->toContain('signature=')->not->toContain('evil.example');
});
