<?php

declare(strict_types=1);

/*
 * Under Laravel Octane (Swoole, RoadRunner, FrankenPHP) one booted app serves many
 * requests: each request runs in a clone of it, and `app()` is that clone. A
 * provider's `$this->app` stays the boot-time app, so a closure that runs during a
 * request and resolves through it gets a second copy of every per-request (scoped)
 * service: the Gate's read-only-token check read a TokenScope the API middleware
 * never set, so a read-only AI token could write. Providers resolve with `app()`.
 */

it('resolves services in providers through app(), never the boot-time $this->app', function (): void {
    $offenders = [];
    foreach (['admin', 'cms', 'starter-kit'] as $package) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2)."/packages/{$package}/src", FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            foreach (file($file->getPathname()) ?: [] as $number => $line) {
                if (preg_match('/\$this->app->(make|makeWith|get)\(/', $line) === 1) {
                    $offenders[] = $file->getPathname().':'.($number + 1);
                }
            }
        }
    }

    expect($offenders)->toBe([]);
});
