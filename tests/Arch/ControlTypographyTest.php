<?php

declare(strict_types=1);

it('documents the standard and compact control sizes', function () {
    $guide = (string) file_get_contents(dirname(__DIR__, 2).'/packages/admin/docs/frontend.md');

    expect($guide)->toContain('text inputs and select triggers are 40px high')
        ->toContain('16px below the `md` breakpoint and 14px from `md` up')
        ->toContain('compact select trigger uses 32px height and 14px text');
});
