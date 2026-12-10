<?php

declare(strict_types=1);

namespace Sunrice\Tests\Admin\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Sunrice\Admin\Resources\Forms\Form;
use Sunrice\Admin\Resources\Forms\TextInput;
use Sunrice\Admin\Resources\Resource;
use Sunrice\Admin\Resources\Tables\Column;
use Sunrice\Admin\Resources\Tables\Table;

/** Notes (with a trash) whose delete skips it: deletes for good. */
final class ForcefulNoteResource extends Resource
{
    protected static string $model = Note::class;

    public static function key(): string
    {
        return 'forceful-notes';
    }

    public static function form(Form $form): Form
    {
        return $form->schema([TextInput::make('title')->required()]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([Column::make('title')]);
    }

    public static function deleteRecord(Model $record): void
    {
        $record->forceDelete();
    }
}
