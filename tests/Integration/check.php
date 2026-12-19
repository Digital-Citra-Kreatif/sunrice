<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Sunrice\Admin\Panel;

try {
    require getcwd().'/vendor/autoload.php';
    $app = require getcwd().'/bootstrap/app.php';
    $kernel = $app->make(Kernel::class);

    function check(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new RuntimeException($message);
        }
    }

    foreach (['/admin', '/account'] as $path) {
        $request = Request::create($path);
        $response = $kernel->handle($request);
        check($response->isRedirect('http://localhost'.$path.'/login'), "Unexpected guest redirect from $path");
        $kernel->terminate($request, $response);
    }

    foreach (['/admin/login', '/account/login'] as $path) {
        $request = Request::create($path);
        $response = $kernel->handle($request);
        check($response->isOk(), "$path returned ".$response->getStatusCode());
        $kernel->terminate($request, $response);
    }

    $panel = $app->make(Panel::class);
    $plugins = array_map(get_class(...), $panel->getPlugins());
    foreach (glob('vendor/sunrice/*/composer.json') as $path) {
        $extra = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR)['extra']['laravel'];
        foreach ($extra['providers'] as $provider) {
            check($app->getProvider($provider) !== null, "Missing provider $provider");
        }
        foreach ($extra['sunrice-plugins'] ?? [] as $plugin) {
            check(in_array($plugin, $plugins, true), "Missing plugin $plugin");
        }
    }
    foreach (['account', 'cms', 'commerce', 'commerce-biteship', 'locations', 'content-restriction', 'starter-kit', 'ai-assistant', 'visual-editor'] as $id) {
        check($panel->hasPlugin($id), "Missing plugin $id");
    }
    foreach (['sunrice_entries', 'content_restrictions', 'account_profiles', 'commerce_products', 'commerce_locations', 'commerce_location_stock', 'commerce_location_movements', 'commerce_location_transfers'] as $table) {
        check(Schema::hasTable($table), "Missing table $table");
    }
    check(DB::table('roles')->exists() && DB::table('permissions')->exists(), 'Roles and permissions were not installed');

    function assetMatches(string $root, string $package, string $path): void
    {
        $source = "$root/packages/$package/dist/$path";
        $public = "public/vendor/sunrice-$package/$path";
        check(is_file($source) && filesize($source) > 0 && is_file($public)
            && hash_file('sha256', $source) === hash_file('sha256', $public), "Missing or stale asset $public");
    }

    $root = $argv[1];
    assetMatches($root, 'admin', 'manifest.json');
    $manifest = json_decode(file_get_contents('public/vendor/sunrice-admin/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
    check(! empty($manifest), 'Empty Admin manifest');
    foreach ($manifest as $entry) {
        foreach ([$entry['file'], ...($entry['css'] ?? []), ...($entry['assets'] ?? [])] as $file) {
            assetMatches($root, 'admin', $file);
        }
    }
    assetMatches($root, 'cms', 'admin.css');
    assetMatches($root, 'cms', 'admin.js');
    $entry = file_get_contents('public/vendor/sunrice-cms/admin.js');
    preg_match_all('~[\'"]\./(chunks/[^\'"]+)[\'"]~', $entry, $matches);
    check(count($matches[1]) > 0, 'Expected CMS imports');
    foreach ($matches[1] as $chunk) {
        assetMatches($root, 'cms', $chunk);
    }

    echo 'Verified installation, assets, guest redirects and login pages with '.implode(', ', array_keys($plugins)).PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, $e.PHP_EOL);
    exit(1);
}
