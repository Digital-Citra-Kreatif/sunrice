<?php

declare(strict_types=1);

use Sunrice\Admin\Panel;
use Sunrice\Cms\CmsPlugin;
use Sunrice\Cms\Models\Collection;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

it('keeps the panel and public reading directions independent', function (string $panelLocale, string $panelDirection, string $siteLocale, string $siteDirection) {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    config([
        'sunrice-admin.locales' => ['en' => 'English', 'ar' => 'Arabic'],
        'sunrice-admin.locale' => $panelLocale,
        'sunrice-admin.rtl_locales' => ['ar'],
        'sunrice-cms.locales' => [$siteLocale],
    ]);
    Collection::query()->create(['handle' => 'blog', 'title' => 'Blog', 'route' => '/blog/{slug}', 'listing_route' => '/blog']);

    actingAs(adminUser(Panel::ACCESS, 'cms.entries.view'));
    get('/admin/cms/collections/blog/entries')->assertOk()
        ->assertSee('<html lang="'.$panelLocale.'" dir="'.$panelDirection.'"', false);
    get('/blog')->assertOk()->assertSee('<html lang="'.$siteLocale.'" dir="'.$siteDirection.'"', false);
})->with([
    'RTL panel with LTR site' => ['ar', 'rtl', 'en', 'ltr'],
    'LTR panel with RTL site' => ['en', 'ltr', 'ar', 'rtl'],
]);
