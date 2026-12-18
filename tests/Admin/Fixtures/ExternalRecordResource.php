<?php

declare(strict_types=1);

namespace Sunrice\Tests\Admin\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Sunrice\Admin\Resources\Forms\Form;
use Sunrice\Admin\Resources\Forms\RichText;
use Sunrice\Admin\Resources\Forms\TextInput;
use Sunrice\Admin\Resources\Resource;
use Sunrice\Admin\Resources\Tables\Column;
use Sunrice\Admin\Resources\Tables\Table;

final class ExternalRecordResource extends Resource
{
    protected static string $model = ExternalResourceRecord::class;

    public static function form(Form $form): Form
    {
        return $form->schema([
            TextInput::make('title')->required(),
            RichText::make('content')->loadUsing(fn (Model $record) => $record->getAttribute('body'))
                ->saveUsing(fn (Model $record, mixed $value) => $record->update(['body' => $value])),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([Column::make('title')]);
    }
}
