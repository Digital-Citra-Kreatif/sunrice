<?php

declare(strict_types=1);

use Sunrice\Cms\Fields\Field;
use Sunrice\Cms\Fields\HydrationContext;
use Sunrice\Cms\Fields\Schema;
use Sunrice\Cms\Support\ConditionalText;

it('retains access markers for editing and omits protected text without a policy', function () {
    $schema = Schema::make([Field::make('body', 'rich_text')]);
    $data = $schema->normalize(['body' => '<p>First</p><section data-audience="roles" data-roles="[&quot;gold&quot;]"><p>Only gold</p></section><hr data-paywall="1"><p>Private</p>']);
    expect($data['body'])->toContain('data-audience', 'data-roles', 'gold', 'data-paywall', 'Private')
        ->and($schema->hydrate($data, new HydrationContext('en'))['body'])->toBe('<p>First</p>')
        ->and(ConditionalText::render($data['body'], index: true))->toBe('<p>First</p>')
        ->and(ConditionalText::render($data['body'], preview: true))->toBe('<p>First</p><p>Only gold</p><p>Private</p>');
});

it('cuts the whole field at nested dividers', function () {
    expect(ConditionalText::render('<ul><li>Open<hr data-paywall="1">closed</li><li>hidden</li></ul><p>hidden too</p>'))->toBe('<ul><li>Open</li></ul>');
});
