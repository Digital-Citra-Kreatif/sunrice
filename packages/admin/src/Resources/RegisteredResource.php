<?php

declare(strict_types=1);

namespace Sunrice\Admin\Resources;

use Closure;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Connection;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Sunrice\Admin\Activity\ActivityLog;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Resources\Forms\Form;
use Sunrice\Admin\Resources\Tables\Table;
use Throwable;

/**
 * A resource on a panel, with its permission prefix (none in a named
 * panel: NamedPanelRules), and its form and table built once per request.
 *
 * @internal
 */
final class RegisteredResource
{
    use DetectsConcurrencyErrors;

    /** In attempt(): whether what this try wrote is in the database for good. */
    private ?bool $written = null;

    private ?Form $form = null;

    private ?Table $table = null;

    private ?string $recordKey = null;

    /**
     * @param  class-string<\Sunrice\Admin\Resources\Resource>  $class
     * @param  string|null  $path  its address under the panel: a plugin's under the plugin's id ("cms/forms"), the app's at its key
     */
    public function __construct(
        public readonly string $class,
        public readonly ?string $permissionPrefix,
        private readonly ?string $path = null,
        private readonly string $panel = Panel::DEFAULT,
    ) {}

    /** Whether it's in a named panel. */
    private function isNamed(): bool
    {
        return $this->panel !== Panel::DEFAULT;
    }

    /** Its address under the panel: "products", or "shop/products" for a plugin's. */
    public function path(): string
    {
        return $this->path ?? $this->key();
    }

    public function key(): string
    {
        return $this->class::key();
    }

    /** Its route names' area: "products", or "shop.products" for a plugin's (sunrice.admin.shop.products.index). */
    public function routeArea(): string
    {
        return str_replace('/', '.', $this->path());
    }

    /** The full name of one of its routes: "sunrice.admin.shop.products.edit", with the id of its panel. */
    public function routeName(string $action): string
    {
        return "sunrice.{$this->panel}.{$this->routeArea()}.{$action}";
    }

    /** The attribute in its records' addresses: Resource::recordKey(), else the primary key. */
    public function recordKey(): string
    {
        // A plain instance, not newRecord(): that prepares a record to create
        // (a new user's random password is hashed there), and this runs per row.
        return $this->recordKey ??= $this->class::recordKey() ?? $this->blankModel()->getKeyName();
    }

    /** An unsaved instance of its model, as the model makes it: for its key name or relations, never to save. */
    public function blankModel(): Model
    {
        $model = $this->class::model();

        return new $model;
    }

    /** A record's value in its addresses. */
    public function recordKeyOf(Model $record): string
    {
        $value = $record->getAttribute($this->recordKey());

        return is_scalar($value) ? (string) $value : '';
    }

    /** Whether its model goes to the trash when deleted (SoftDeletes): the list then has a trash. */
    public function softDeletes(): bool
    {
        return in_array(SoftDeletes::class, class_uses_recursive($this->class::model()), true);
    }

    /**
     * Something that writes, tried again when the database undid it for a
     * deadlock: up to Resource::writeAttempts() times. `$try` finds or makes
     * its record itself, as the one from an undone try says it was saved,
     * and writes in write(). Once that is committed there's no other try,
     * whatever fails after it, nor inside someone else's transaction, which
     * is undone as a whole.
     *
     * @template T
     *
     * @param  Closure(): T  $try
     * @return T
     */
    public function attempt(Closure $try): mixed
    {
        $attempts = $this->blankModel()->getConnection()->transactionLevel() === 0 ? $this->class::writeAttempts() : 1;
        if ($attempts <= 1) {
            return $try();
        }

        return app(ActivityLog::class)->afterCommit(function () use ($try, $attempts): mixed {
            try {
                for ($attempt = 1; ; $attempt++) {
                    $this->written = false;
                    try {
                        return $try();
                    } catch (Throwable $e) {
                        if ($attempt >= $attempts || ! $this->undone($e)) {
                            throw $e;
                        }
                    }
                }
            } finally {
                $this->written = null;
            }
        });
    }

    /** Whether a try left nothing behind, and may do better again. */
    private function undone(Throwable $e): bool
    {
        return $this->written === false && $this->causedByConcurrencyError($e);
    }

    /**
     * What a try writes: all of it or nothing, when there may be another
     * try. Otherwise as it comes.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    public function write(Closure $write): mixed
    {
        if ($this->written === null) {
            return $write();
        }

        return $this->blankModel()->getConnection()->transaction(function (Connection $connection) use ($write): mixed {
            // In a transaction of its own, the first to end: its callback runs before any of $write's, which may fail.
            $connection->transaction(fn () => $connection->afterCommit(function (): void {
                $this->written = true;
            }));

            return $write();
        });
    }

    public function form(): Form
    {
        return $this->form ??= $this->isNamed() ? NamedPanelRules::form($this->class, $this->class::form(new Form)) : $this->class::form(new Form);
    }

    public function table(): Table
    {
        return $this->table ??= $this->isNamed() ? NamedPanelRules::table($this->class, $this->class::table(new Table)) : $this->class::table(new Table);
    }

    /** @return Builder<Model> Resource::query() */
    public function query(): Builder
    {
        return $this->narrow($this->class::query());
    }

    /**
     * Its records after more was asked of them (a filter's own query).
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public function narrow(Builder $query): Builder
    {
        return $this->isNamed() ? NamedPanelRules::narrow($query, "The records of {$this->class}") : $query;
    }

    /**
     * Whether a record query() gave may be shown at all. In a named panel
     * one that may not is as if it weren't there; in the default panel
     * each screen asks for the ability it needs.
     */
    public function shows(Authorizable $user, Model $record): bool
    {
        return ! $this->isNamed() || $this->allows($user, 'view', $record);
    }

    public function gate(): ResourceGate
    {
        return new ResourceGate($this->class, $this->permissionPrefix);
    }

    public function allows(Authorizable $user, string $ability, ?Model $record = null): bool
    {
        return $this->gate()->allows($user, $ability, $record);
    }

    /** @return Closure(Authorizable): bool */
    public function visibleTo(): Closure
    {
        return fn (Authorizable $user): bool => $this->allows($user, 'view');
    }
}
