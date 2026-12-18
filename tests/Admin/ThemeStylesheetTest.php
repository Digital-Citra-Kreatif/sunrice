<?php

declare(strict_types=1);

use Sunrice\Admin\Panel;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

it('loads the app theme on sign-in and the panel when configured', function () {
    usePanel();
    get('/admin/login')->assertOk()->assertDontSee('data-sunrice-theme', false);

    config([
        'sunrice-admin.font.family' => 'Georgia',
        'sunrice-admin.theme.stylesheet' => 'css/admin-theme.css',
    ]);
    $theme = '<link rel="stylesheet" href="'.asset('css/admin-theme.css').'" data-sunrice-theme>';
    get('/admin/login')->assertOk()->assertSeeInOrder(['--sunrice-font:', $theme], false);

    actingAs(adminUser(Panel::ACCESS));
    get('/admin')->assertOk()->assertSee($theme, false);
});
