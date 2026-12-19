<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$version = ltrim((string) InstalledVersions::getPrettyVersion('sunrice/commerce'), 'v');
$role = ['name' => 'integration-store-manager', 'guard_name' => 'web'];
$cart = ['token' => 'upgrade-probe', 'locale' => 'id', 'currency' => 'IDR', 'status' => 'active'];
if ($argv[1] === 'seed') {
    if ($version !== '0.6.149') {
        throw new RuntimeException('Unexpected Commerce baseline');
    }
    DB::table('roles')->insert($role);
    DB::table('commerce_carts')->insert($cart);
    file_put_contents('public/vendor/sunrice-cms/admin.js', 'stale asset');
    file_put_contents('upgrade-state.json', json_encode(DB::table('roles')->where($role)->first(), JSON_THROW_ON_ERROR));
} elseif (version_compare($version, '0.6.151', '<')
    || ! DB::table('commerce_carts')->where($cart)->exists()
    || file_get_contents('upgrade-state.json') !== json_encode(DB::table('roles')->where($role)->first(), JSON_THROW_ON_ERROR)) {
    throw new RuntimeException('Commerce upgrade or existing role preservation failed');
} else {
    echo "Verified Commerce upgrade to $version and retained role and cart".PHP_EOL;
}
