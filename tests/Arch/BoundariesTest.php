<?php

declare(strict_types=1);

/*
 * The package boundaries. The panel must work in apps without the CMS,
 * so it may never know the CMS exists; the CMS reaches the panel only
 * through what a third-party plugin could use too.
 */

arch('the panel never uses the CMS')
    ->expect('Sunrice\Admin')
    ->not->toUse('Sunrice\Cms');

arch('neither the panel nor the CMS uses the starter kit')
    ->expect(['Sunrice\Admin', 'Sunrice\Cms'])
    ->not->toUse('Sunrice\StarterKit');

arch('every file declares strict types')
    ->expect(['Sunrice\Admin', 'Sunrice\Cms', 'Sunrice\StarterKit'])
    ->toUseStrictTypes();

arch('no debugging leftovers')
    ->expect(['dd', 'dump', 'ddd', 'ray', 'var_dump', 'print_r'])
    ->not->toBeUsed();

/*
 * spatie/laravel-responsecache is optional: the classes built on it
 * (they extend or implement its types) are only named for its config,
 * never called, so nothing loads them in an app without the package.
 */
test('the classes built on the optional responsecache are never called', function () {
    $built = ['PageCacheHasher', 'PageCacheProfile', 'PageCacheSerializer', 'HoneypotReplacer'];
    $calls = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/packages/cms/src')) as $file) {
        if ($file->getExtension() !== 'php' || in_array($file->getBasename('.php'), $built, true)) {
            continue;
        }
        if (preg_match_all('/\b('.implode('|', $built).')::(?!class\b)\w+/', (string) file_get_contents($file->getPathname()), $found) > 0) {
            $calls[] = $file->getBasename().': '.implode(', ', array_unique($found[0]));
        }
    }

    expect($calls)->toBe([]);
});

/*
 * mergeConfigFrom() merges only the top level, so a config file published
 * on an older version would miss the keys added under its sections since:
 * packages merge theirs with PackageConfig::merge().
 */
test('packages merge their config at every depth', function () {
    $found = [];
    foreach (['admin', 'cms', 'starter-kit'] as $package) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/packages/'.$package.'/src')) as $file) {
            if ($file->getExtension() === 'php' && str_contains((string) file_get_contents($file->getPathname()), '->mergeConfigFrom(')) {
                $found[] = $package.'/'.$file->getBasename();
            }
        }
    }

    expect($found)->toBe([]);
});

/*
 * Restricted hosting (RunCloud's default PHP-FPM, much shared hosting) lists
 * fpassthru in disable_functions, and Laravel's Storage download() and
 * response() stream with it: packages send files with
 * Sunrice\Admin\Support\FileStream instead.
 */
arch('no fpassthru, which restricted hosting disables')
    ->expect('fpassthru')
    ->not->toBeUsed();

test('packages stream disk files with FileStream, not Storage download() or response()', function () {
    $found = [];
    foreach (['admin', 'cms', 'starter-kit'] as $package) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/packages/'.$package.'/src')) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            // The code without its comments, which may name what they avoid.
            $code = implode('', array_map(fn ($token) => is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token, token_get_all((string) file_get_contents($file->getPathname()))));
            if (preg_match('/\bfpassthru\s*\(|Storage::(?:disk\([^;]*?\)|[a-z]+\([^;]*?\))?\s*->\s*(?:download|response)\s*\(|\$(?:disk|storage|filesystem)\w*\s*->\s*(?:download|response)\s*\(/is', $code) === 1) {
                $found[] = $package.'/'.$file->getBasename();
            }
        }
    }

    expect($found)->toBe([]);
});
