<?php

declare(strict_types=1);

use Sunrice\Admin\Panel;
use Sunrice\Cms\CmsPlugin;
use Sunrice\Cms\Models\Collection;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

it('loads the app theme on CMS admin pages while the public layout owns its styles', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    config(['sunrice-admin.theme.stylesheet' => 'css/admin-theme.css']);
    Collection::query()->create(['handle' => 'blog', 'title' => 'Blog', 'route' => '/blog/{slug}', 'listing_route' => '/blog']);

    actingAs(adminUser(Panel::ACCESS, 'cms.entries.view'));
    get('/admin/cms/collections/blog/entries')->assertOk()->assertSee('data-sunrice-theme', false);
    get('/blog')->assertOk()->assertDontSee('css/admin-theme.css', false);
});
