<?php

declare(strict_types=1);

namespace Sunrice\Tests\Admin\Fixtures;

use Closure;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Sunrice\Admin\Resources\Forms\BelongsToManySelect;
use Sunrice\Admin\Resources\Forms\BelongsToSelect;
use Sunrice\Admin\Resources\Forms\Form;
use Sunrice\Admin\Resources\Forms\TextInput;
use Sunrice\Admin\Resources\Resource;
use Sunrice\Admin\Resources\Tables\Action;
use Sunrice\Admin\Resources\Tables\Column;
use Sunrice\Admin\Resources\Tables\Filter;
use Sunrice\Admin\Resources\Tables\Table;

/** The customers' sites in their own panel: each sees their own, and of those not the secret ones. */
final class SiteResource extends Resource
{
    protected static string $model = Site::class;

    /** @var list<string> abilities nobody has */
    public static array $refused = [];

    /** @var (Closure(Form): Form)|null */
    public static ?Closure $form = null;

    /** @var (Closure(Table): Table)|null */
    public static ?Closure $table = null;

    public static function query(): Builder
    {
        return parent::query()->where('user_id', auth()->id());
    }

    public static function can(Authorizable $user, string $ability, ?Model $record = null): bool
    {
        return ! in_array($ability, self::$refused, true) && $record?->getAttribute('secret') !== true;
    }

    public static function newRecord(): Model
    {
        return new Site(['user_id' => auth()->id()]);
    }

    public static function form(Form $form): Form
    {
        $own = fn (Builder $query): Builder => $query->where('user_id', auth()->id());
        $form->schema([
            TextInput::make('name')->required(),
            BelongsToSelect::make('label')->query($own),
            BelongsToManySelect::make('labels')->query($own)->orderColumn('position'),
        ]);

        return self::$form === null ? $form : (self::$form)($form);
    }

    public static function table(Table $table): Table
    {
        $table->columns([Column::make('name')->searchable()->sortable(), Column::make('label.name')->state(fn (Model $site): ?string => $site->label?->user_id === auth()->id() ? $site->label?->name : null)])
            ->filters([Filter::make('status')->options(['draft' => 'Draft', 'live' => 'Live'])])
            ->actions([
                Action::make('publish')->handle(fn (Model $site) => $site->update(['status' => 'live'])),
                Action::bulk('archive')->handle(fn (Collection $sites) => $sites->each->update(['status' => 'archived'])),
                Action::make('revive')->trashed()->ability('delete')->handle(fn (Site $site) => $site->restore()),
            ])
            ->exportable();

        return self::$table === null ? $table : (self::$table)($table);
    }
}
