<?php

declare(strict_types=1);

it('keeps the Vite 7 development server above the affected range for CVE-2026-140097', function () {
    $root = dirname(__DIR__, 2);
    $packages = json_decode((string) file_get_contents($root.'/package-lock.json'), true, flags: JSON_THROW_ON_ERROR)['packages'];
    $versions = [];
    foreach ($packages as $path => $package) {
        if (str_ends_with($path, 'node_modules/vite')) {
            $versions[] = $package['version'];
        }
    }
    expect($versions)->not->toBeEmpty();
    foreach ($versions as $version) {
        expect(version_compare($version, '7.3.8', '>='))->toBeTrue();
    }

    foreach (['admin', 'cms', 'admin-sdk'] as $workspace) {
        $manifest = json_decode((string) file_get_contents("{$root}/packages/{$workspace}/package.json"), true, flags: JSON_THROW_ON_ERROR);
        $constraints = [$manifest['devDependencies']['vite']];
        if ($workspace === 'admin-sdk') {
            $constraints[] = $manifest['peerDependencies']['vite'];
        }
        foreach ($constraints as $constraint) {
            expect($constraint)->toMatch('/^\^7\.\d+\.\d+$/')
                ->and(version_compare(substr($constraint, 1), '7.3.8', '>='))->toBeTrue();
        }
    }
});
