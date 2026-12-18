<?php

declare(strict_types=1);

it('documents the default corner radius from the panel stylesheet', function () {
    $admin = dirname(__DIR__, 2).'/packages/admin';
    $stylesheet = (string) file_get_contents($admin.'/resources/css/admin.css');
    $guide = (string) file_get_contents($admin.'/docs/frontend.md');

    expect(preg_match('/^\h*--radius:\h*(\d+(?:\.\d+)?rem);$/m', $stylesheet, $match))->toBe(1);
    expect($guide)->toContain('`--radius` ('.$match[1].')');
});
