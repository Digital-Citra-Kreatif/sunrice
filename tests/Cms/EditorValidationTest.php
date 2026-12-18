<?php

declare(strict_types=1);

use Sunrice\Admin\Panel;
use Sunrice\Cms\CmsPlugin;
use Sunrice\Cms\Models\Collection;
use Sunrice\Cms\Models\Taxonomy;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\post;

it('returns field-specific title and slug errors to the CMS editors', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    Collection::query()->create(['handle' => 'articles', 'title' => 'Articles', 'route' => '/articles/{slug}']);
    Taxonomy::query()->create(['handle' => 'topics', 'title' => 'Topics']);
    actingAs(adminUser(Panel::ACCESS, 'cms.entries.create', 'cms.terms.create'));

    foreach (['/admin/cms/collections/articles/entries', '/admin/cms/taxonomies/topics/terms'] as $url) {
        post($url, ['title' => ''])->assertSessionHasErrors('title');
        post($url, ['title' => 'Sample', 'slug' => str_repeat('s', 201)])->assertSessionHasErrors('slug');
    }
});
