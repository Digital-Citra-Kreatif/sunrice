<?php

declare(strict_types=1);

use Sunrice\Cms\Fields\Field;
use Sunrice\Cms\Fields\HydrationContext;
use Sunrice\Cms\Fields\Schema;

it('keeps imported headings, tables and semantic marks between CMS editing and rendering', function () {
    $schema = Schema::make([Field::make('body', 'rich_text')]);
    $html = '<h1>Guide</h1><p>H<sub>2</sub>O, x<sup>2</sup>, <mark>important</mark></p>'
        .'<table class="compact"><thead><tr><th colspan="2" style="text-align:center">Stock</th></tr></thead><tbody><tr><td>Tea</td><td>4</td></tr></tbody></table><h5>Notes</h5>';
    $saved = str_replace([' class="compact"', ' style="text-align:center"'], '', $html);
    $data = $schema->normalize(['body' => $html]);

    expect($data['body'])->toBe($saved)
        ->and($schema->hydrate($data, new HydrationContext('en'))['body'])->toBe($saved);
});
