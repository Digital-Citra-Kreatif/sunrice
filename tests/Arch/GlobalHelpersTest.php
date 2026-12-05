<?php

declare(strict_types=1);

/*
 * Laravel's global helpers are declared only `if (! function_exists(...))`,
 * so a PHP extension with a function of the same name wins. Swoole (loaded
 * on many hosts, also for PHP-FPM) declares a global defer(callable) without
 * Laravel's $name and $always: a bare defer(..., always: true) then fails
 * with "Unknown named parameter $always", which broke login codes and
 * security alerts. The packages call the namespaced function instead.
 */

it('calls defer() through Illuminate\Support, never the global helper', function (): void {
    $offenders = [];
    foreach (['admin', 'cms', 'starter-kit'] as $package) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2)."/packages/{$package}/src", FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $code = (string) file_get_contents($file->getPathname());
            $imported = str_contains($code, 'use function Illuminate\Support\defer;');
            $tokens = token_get_all($code);
            foreach ($tokens as $i => $token) {
                if (is_array($token) && $token[0] === T_NAME_FULLY_QUALIFIED && strtolower($token[1]) === '\\defer') {
                    $offenders[] = $file->getPathname().':'.$token[2];

                    continue;
                }
                if (! is_array($token) || $token[0] !== T_STRING || strtolower($token[1]) !== 'defer') {
                    continue;
                }
                $before = $i - 1;
                while ($before >= 0 && is_array($tokens[$before]) && $tokens[$before][0] === T_WHITESPACE) {
                    $before--;
                }
                $previous = $tokens[$before] ?? null;
                $method = is_array($previous) && in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true);
                if (! $method && ! $imported) {
                    $offenders[] = $file->getPathname().':'.$token[2];
                }
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('resolves the namespaced defer() to Laravel, with its $always flag', function (): void {
    $parameters = array_map(fn (ReflectionParameter $p): string => $p->getName(), (new ReflectionFunction('Illuminate\Support\defer'))->getParameters());

    expect($parameters)->toContain('always');
});
