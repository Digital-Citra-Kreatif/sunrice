<?php

declare(strict_types=1);

namespace Sunrice\Tests\Admin\Fixtures;

use Sunrice\Admin\Resources\Forms\Code;
use Sunrice\Admin\Resources\Forms\Form;
use Sunrice\Admin\Resources\Forms\TextInput;
use Sunrice\Admin\Settings\Settings;

/** Settings holding code: an HTML snippet and a stylesheet, besides a plain text. */
final class SnippetSettings extends Settings
{
    public string $head = '';

    public string $styles = '';

    public string $note = '';

    public static function key(): string
    {
        return 'snippets';
    }

    public static function label(): string
    {
        return 'Snippets';
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Code::make('head')->language('html')->maxLength(200),
            Code::make('styles')->language('css'),
            TextInput::make('note'),
        ]);
    }
}
