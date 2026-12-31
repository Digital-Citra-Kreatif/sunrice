<?php

declare(strict_types=1);

namespace Sunrice\Admin\Resources;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Sunrice\Admin\Resources\Forms\Form;
use Sunrice\Admin\Resources\Tables\Table;
use Sunrice\Admin\Support\Card;

/**
 * Admin screens for an Eloquent model, described in PHP: a list with
 * search, filters, sorting, actions and CSV export, and create/edit forms.
 * Register it with `$panel->resources(ProductResource::class)`.
 *
 *     final class ProductResource extends Resource
 *     {
 *         protected static string $model = Product::class;
 *
 *         public static function form(Form $form): Form
 *         {
 *             return $form->schema([
 *                 TextInput::make('name')->required(),
 *                 NumberInput::make('price')->min(0)->required(),
 *             ]);
 *         }
 *
 *         public static function table(Table $table): Table
 *         {
 *             return $table->columns([
 *                 Column::make('name')->searchable()->sortable(),
 *                 Column::make('price')->sortable(),
 *             ]);
 *         }
 *     }
 *
 * Who may do what: the model's policy (viewAny, view, create, update,
 * delete) when it has one, otherwise the permissions the panel registers
 * for the resource ("shop.products.view", ".create", ".update", ".delete").
 * `can()` may refuse more. In a named panel (PanelProvider) neither counts:
 * can() is the whole rule there, and query() says which records there are.
 *
 * @api
 */
abstract class Resource
{
    /** @var class-string<Model> */
    protected static string $model;

    /** @return class-string<Model> */
    public static function model(): string
    {
        return static::$model;
    }

    /** The URL segment and key: "products" for Product. */
    public static function key(): string
    {
        return Str::plural(Str::kebab(class_basename(static::model())));
    }

    /**
     * Its address, under the panel's path (a plugin's under the plugin's
     * id: "cms/…"); the key by default. Lowercase letters, numbers and
     * dashes. Route names follow it ("sunrice.admin.cms.collections.*");
     * permissions keep using the key.
     */
    public static function path(): string
    {
        return static::key();
    }

    public static function label(): string
    {
        return Str::headline(Str::plural(class_basename(static::model())));
    }

    public static function singularLabel(): string
    {
        return Str::headline(class_basename(static::model()));
    }

    /** The sidebar item's text; the plural label unless overridden. */
    public static function navigationLabel(): string
    {
        return static::label();
    }

    public static function navigationGroup(): ?string
    {
        return null;
    }

    /** The key of the sidebar item whose submenu should contain this resource. */
    public static function navigationParent(): ?string
    {
        return null;
    }

    /** A lucide icon name (see the panel's navigation icons). */
    public static function navigationIcon(): string
    {
        return 'database';
    }

    public static function navigationSort(): int
    {
        return 100;
    }

    abstract public static function form(Form $form): Form;

    abstract public static function table(Table $table): Table;

    /**
     * The records the resource shows and edits. Narrow it to limit what
     * anyone can reach: records outside it are "not found".
     *
     * @return Builder<Model>
     */
    public static function query(): Builder
    {
        return static::model()::query();
    }

    /**
     * The attribute that names a record in its addresses
     * ("/admin/cms/collections/blog/edit"): the primary key by default.
     * Use a unique attribute that doesn't change often, like a handle.
     */
    public static function recordKey(): ?string
    {
        return null;
    }

    /**
     * Where the list's title link of `$record` goes, when not its edit
     * page (a full address): a menu's links, say, with its settings in the
     * row's Edit. Null: the edit page.
     */
    public static function recordUrl(Model $record): ?string
    {
        return null;
    }

    /**
     * Brings a record back from the trash (models with SoftDeletes): the
     * list's Restore, once the user may delete it. Throw
     * `Sunrice\Admin\Resources\Tables\ActionFailed` to refuse with a message.
     */
    public static function restoreRecord(Model $record): void
    {
        if (method_exists($record, 'restore')) {
            $record->restore();
        }
    }

    /**
     * Deletes a record in the trash for good (models with SoftDeletes):
     * the trash's Permanently delete, once the user may delete it.
     * Override it to remove what belongs to the record too, or throw
     * `Sunrice\Admin\Resources\Tables\ActionFailed` to refuse with a message.
     */
    public static function forceDeleteRecord(Model $record): void
    {
        $record->forceDelete();
    }

    /** The new record the create form fills. */
    public static function newRecord(): Model
    {
        $model = static::model();

        return new $model;
    }

    /**
     * Deletes a record: the row's Delete, the edit page's and bulk
     * delete, once authorized. Override it to delete through an action of
     * your own, or throw `Sunrice\Admin\Resources\Tables\ActionFailed` to
     * refuse with a message.
     */
    public static function deleteRecord(Model $record): void
    {
        $record->delete();
    }

    /**
     * How many times a save, delete, restore or action is tried when the
     * database undoes it for a deadlock: once, or more for a resource whose
     * writes lock rows (counting what's left before taking one).
     *
     * Each try starts from the record as it is then and writes in a
     * transaction of its own. It runs validateRecord() again, which may only
     * check, and the fields' and the model's hooks and the action's handler,
     * which may only write to the model's database: leave mail, uploads, calls and
     * jobs to `DB::afterCommit()` (or an event that is dispatched after
     * commit), which runs once, after the try that was kept. The panel's
     * activity lines are.
     */
    public static function writeAttempts(): int
    {
        return 1;
    }

    /**
     * Additional validation before saving `$record` (`'create'` or `'edit'`).
     *
     * @param  array<mixed>  $input
     *
     * @throws ValidationException
     */
    public static function validateRecord(Model $record, array $input, string $operation): void {}

    /**
     * A further check after the policy or permissions allowed `$ability`
     * ("view", "create", "update", "delete" or an action's ability): it can
     * only refuse. `$record` is null for the list, the create form and
     * whether to offer bulk actions (each selected record is checked too).
     *
     * In a named panel it's the only check, for "export" too, so a resource
     * there must have one: true lets the person in, and a record they may
     * not "view" is not found.
     */
    public static function can(Authorizable $user, string $ability, ?Model $record = null): bool
    {
        return true;
    }

    /**
     * Read-only cards beside the edit form of `$record`, shown to `$user`
     * (who may update it): status, history, related records. Nothing by
     * default. Called once per edit page; load what the cards need here.
     *
     * @return list<Card>
     */
    public static function aside(Model $record, Authorizable $user): array
    {
        return [];
    }

    /**
     * Links in the list page's "⋮" menu for `$user` (beside Export): related
     * pages, settings. `url` is a full address or one under the panel's
     * path; links with the same `group` sit together under it; `external`
     * opens another site in a new tab. Nothing by default.
     *
     *     return [['label' => 'Submissions', 'url' => 'cms/submissions', 'group' => 'Forms']];
     *
     * @return list<array{label: string, url: string, group?: string, external?: bool}>
     */
    public static function links(Authorizable $user): array
    {
        return [];
    }

    /** A record's name in headings and messages. */
    public static function title(Model $record): string
    {
        foreach (['name', 'title', 'label', 'email'] as $attribute) {
            $value = $record->getAttribute($attribute);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        $key = $record->getKey();

        return static::singularLabel().' #'.(is_scalar($key) ? (string) $key : '');
    }
}
