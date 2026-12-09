<?php

declare(strict_types=1);

use Sunrice\Admin\Assets\PluginBundle;
use Sunrice\Admin\Support\Paths;

afterEach(fn () => Paths::assumeWindows(null));

it('normalizes Windows paths: one separator, no duplicates, dots resolved, drive and case kept', function () {
    Paths::assumeWindows(true);

    expect(Paths::normalize('C:\proj\public\vendor/sunrice-cms'))->toBe('C:/proj/public/vendor/sunrice-cms')
        ->and(Paths::normalize('C:\\proj\\\\public//x\\'))->toBe('C:/proj/public/x')
        ->and(Paths::normalize('C:\proj\public\..\app\.\x'))->toBe('C:/proj/app/x')
        ->and(Paths::normalize('C:\..\x'))->toBe('C:/x')
        ->and(Paths::normalize('C:\\'))->toBe('C:/')
        ->and(Paths::normalize('\\\\server\share\a\..\b'))->toBe('//server/share/b')
        ->and(Paths::normalize('..\a\..\..\b'))->toBe('../../b');
});

it('leaves a Linux path as it is, backslash included', function () {
    Paths::assumeWindows(false);

    expect(Paths::normalize('/var/www//app/./public/'))->toBe('/var/www/app/public')
        ->and(Paths::normalize('/var/www/a/../b'))->toBe('/var/www/b')
        ->and(Paths::normalize('/'))->toBe('/')
        ->and(Paths::normalize('/var/we\ird'))->toBe('/var/we\ird');
});

it('says whether a path is inside a folder, on Windows', function () {
    Paths::assumeWindows(true);

    expect(Paths::inside('C:\proj\public\vendor/sunrice-cms', 'C:\proj\public'))->toBeTrue()
        ->and(Paths::inside('C:\proj\public', 'C:/proj/public/'))->toBeTrue()
        ->and(Paths::inside('c:/PROJ/Public/x', 'C:\proj\public'))->toBeTrue()
        ->and(Paths::inside('C:/proj/public-old/x', 'C:\proj\public'))->toBeFalse()
        ->and(Paths::inside('C:\proj\public\..\app\x', 'C:\proj\public'))->toBeFalse()
        ->and(Paths::inside('D:\proj\public\x', 'C:\proj\public'))->toBeFalse()
        ->and(Paths::under('C:\proj\public\vendor/sunrice-cms', 'C:\proj\public'))->toBe('vendor/sunrice-cms')
        ->and(Paths::under('C:\proj\public', 'C:\proj\public'))->toBe('');
});

it('compares case-sensitively and only by "/" on Linux', function () {
    Paths::assumeWindows(false);

    expect(Paths::inside('/srv/app/public/vendor/shop', '/srv/app/public'))->toBeTrue()
        ->and(Paths::inside('/srv/app/Public/x', '/srv/app/public'))->toBeFalse()
        ->and(Paths::inside('/srv/app/public-old/x', '/srv/app/public'))->toBeFalse()
        ->and(Paths::inside('/srv/app/public/../app/x', '/srv/app/public'))->toBeFalse()
        ->and(Paths::inside('/srv/app/public', '/srv/app/public/'))->toBeTrue()
        ->and(Paths::inside('/srv/else/x', '/'))->toBeTrue()
        ->and(Paths::under('/srv/app/public/vendor/shop', '/srv/app/public'))->toBe('vendor/shop');
});

it('treats a Windows folder out of public/ as outside, and a sibling named public-old too', function (string $published) {
    Paths::assumeWindows(true);
    app()->usePublicPath('C:\proj\public');

    $bundle = PluginBundle::make('shop')->module('admin.js')->publishedFrom('C:\proj\dist', $published);

    expect($bundle->misconfiguration())->toContain('outside public/');
})->with(['C:/proj/public-old/x', 'C:\proj\public\..\app\shop', 'D:\other\public\shop']);

it('accepts a Windows folder with mixed separators under public/', function () {
    Paths::assumeWindows(true);
    app()->usePublicPath('C:\proj\public');

    $bundle = PluginBundle::make('cms')->module('admin.js')->publishedFrom('C:\proj\vendor\sunrice\cms\dist', 'C:\proj\public\vendor/sunrice-cms');

    expect($bundle->misconfiguration())->toBeNull()
        ->and($bundle->getModule())->toContain('vendor/sunrice-cms/admin.js')
        ->and($bundle->getModule())->not->toContain('C:')
        ->and($bundle->publishedPath())->toBe('C:/proj/public/vendor/sunrice-cms')
        ->and($bundle->sourcePath())->toBe('C:/proj/vendor/sunrice/cms/dist');
});

it('keeps publishedFrom() as it was on Linux', function () {
    Paths::assumeWindows(false);
    app()->usePublicPath('/srv/app/public');

    $inside = PluginBundle::make('shop')->module('admin.js')->publishedFrom('/srv/dist/', '/srv/app/public/vendor/shop/');
    $outside = PluginBundle::make('shop')->module('admin.js')->publishedFrom('/srv/dist', '/srv/app/public-old/shop');

    expect($inside->misconfiguration())->toBeNull()
        ->and($inside->publishedPath())->toBe('/srv/app/public/vendor/shop')
        ->and($inside->sourcePath())->toBe('/srv/dist')
        ->and($outside->misconfiguration())->toContain('outside public/');
});
