<?php

declare(strict_types=1);

it('documents the default corner radius from the panel stylesheet', function () {
    $admin = dirname(__DIR__, 2).'/packages/admin';
    $stylesheet = (string) file_get_contents($admin.'/resources/css/admin.css');
    $guide = (string) file_get_contents($admin.'/docs/frontend.md');

    expect(preg_match('/^\h*--radius:\h*(\d+(?:\.\d+)?rem);$/m', $stylesheet, $match))->toBe(1);
    expect($guide)->toContain('`--radius` ('.$match[1].')');
});

it('documents the shared shell padding and page title scale', function () {
    $admin = dirname(__DIR__, 2).'/packages/admin';
    $layout = (string) file_get_contents($admin.'/resources/js/layouts/AppLayout.tsx');
    $stylesheet = (string) file_get_contents($admin.'/resources/css/admin.css');
    $guide = (string) file_get_contents($admin.'/docs/frontend.md');

    expect(preg_match('/<main\b[^>]*\bclassName="([^"]+)"/', $layout, $main))->toBe(1);
    $classes = preg_split('/\s+/', $main[1]) ?: [];
    $padding = array_filter($classes, fn (string $class) => preg_match('/^(?:md:|lg:)?p-\d+$/', $class) === 1);
    expect($padding)->toHaveCount(3);
    foreach ($padding as $utility) {
        expect($guide)->toContain('`'.$utility.'`');
    }
    expect(preg_match('/@utility\h+sunrice-page-title\h*\{\s*font-size:\h*([^;]+);/', $stylesheet, $title))->toBe(1);
    expect($guide)->toContain('`'.$title[1].'`');
});
