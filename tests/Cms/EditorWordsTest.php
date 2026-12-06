<?php

declare(strict_types=1);

use Sunrice\Admin\Panel;
use Sunrice\Cms\CmsPlugin;
use Sunrice\Cms\Fields\Field;
use Sunrice\Cms\Fields\Schema;
use Sunrice\Cms\Models\Blueprint;
use Sunrice\Cms\Models\Collection;

/*
 * Blueprints written in English read in the panel's language where a
 * translation exists: field labels, help, option labels and a repeater's
 * row name in the editor, collection titles in the sidebar.
 */

it('says field labels, help, options and a translated repeater\'s row name in the panel\'s language', function () {
    app()->setLocale('id');
    $fields = Schema::make([
        new Field('summary', 'textarea', 'Description', instructions: 'Pages'),
        new Field('kind', 'select', 'Options', config: ['options' => [['value' => 'a', 'label' => 'Show'], ['value' => 'b', 'label' => 'Not a known word']]]),
        new Field('rows', 'repeater', 'Options', fields: [new Field('label', 'text', 'Label')]),
        new Field('own', 'repeater', 'Specs', config: ['item_label' => 'spec'], fields: [new Field('value', 'text', 'Value')]),
        new Field('mine', 'text', 'Kata saya sendiri'),
    ])->toAdmin();

    expect($fields[0])->label->toBe('Deskripsi')->instructions->toBe('Halaman')
        ->and(array_column($fields[1]['config']['options'], 'label'))->toBe(['Tampilkan', 'Not a known word'])
        ->and($fields[2]['label'])->toBe('Opsi')
        ->and($fields[2]['config']['item_label'])->toBe('opsi')
        ->and($fields[2]['fields'][0]['label'])->toBe('Label')
        ->and($fields[3]['config']['item_label'])->toBe('spec')
        ->and($fields[4]['label'])->toBe('Kata saya sendiri');

    // In English nothing changes, and an untranslated repeater keeps the editor's own row name.
    app()->setLocale('en');
    $english = Schema::make([new Field('rows', 'repeater', 'Options', fields: [new Field('label', 'text', 'Label')])])->toAdmin();
    expect($english[0]['label'])->toBe('Options')->and($english[0]['config'] ?? [])->not->toHaveKey('item_label');
});

it('names collections in the sidebar in the panel\'s language where a translation exists', function () {
    usePanel(fn (Panel $panel) => $panel->plugin(CmsPlugin::make()));
    Blueprint::query()->create(['handle' => 'post', 'title' => 'Post', 'fields' => []]);
    Collection::query()->create(['handle' => 'pages', 'title' => 'Pages', 'blueprint' => 'post']);
    Collection::query()->create(['handle' => 'notes', 'title' => 'Catatan toko', 'blueprint' => 'post']);
    app()->setLocale('id');

    $labels = collect(app(Panel::class)->navigationFor(adminUser(Panel::ACCESS, 'cms.entries.view')))
        ->flatMap(fn (array $group) => array_column($group['items'], 'label'))->all();

    expect($labels)->toContain('Halaman')->toContain('Catatan toko')->not->toContain('Pages');
});
