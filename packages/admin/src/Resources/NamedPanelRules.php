<?php

declare(strict_types=1);

namespace Sunrice\Admin\Resources;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use ReflectionMethod;
use Sunrice\Admin\Ai\PanelServer;
use Sunrice\Admin\Ai\Tool;
use Sunrice\Admin\Exceptions\PanelMisconfigured;
use Sunrice\Admin\Panels;
use Sunrice\Admin\Resources\Forms\Field;
use Sunrice\Admin\Resources\Forms\Form;
use Sunrice\Admin\Resources\Tables\Table;
use Sunrice\Admin\Users\RoleResource;
use Sunrice\Admin\Users\UserResource;

/**
 * What a resource or a tool must be to stand in a named panel, where no permission
 * or policy guards it: only its own can() and query() do. What they
 * wouldn't cover is refused.
 *
 * @internal
 */
final class NamedPanelRules
{
    /**
     * When the app has booted, with a form and a table of its own: the ones a request uses are made in that request.
     *
     * @param  class-string<\Sunrice\Admin\Resources\Resource>  $class
     */
    public static function check(string $class): void
    {
        // Written to refuse more than the staff's permissions do, their can() would let everyone in here.
        $staff = array_map(fn (RegisteredResource $resource): string => $resource->class, Panels::default()->getResources());
        if (is_a($class, UserResource::class, true) || is_a($class, RoleResource::class, true) || in_array($class, $staff, true)) {
            throw self::refused($class, 'it\'s the default panel\'s: write one for this panel');
        }
        foreach (['can' => 'who may do what', 'query' => 'which records there are for the person signed in'] as $method => $says) {
            if ((new ReflectionMethod($class, $method))->class === Resource::class) {
                throw self::refused($class, "it needs a {$method}() of its own, which says {$says}");
            }
        }
        self::form($class, $class::form(new Form));
        self::table($class, $class::table(new Table));
    }

    /**
     * A tool of the staff's counts on the staff's permissions, or on nobody else reaching it.
     *
     * @param  class-string<Tool>  $class
     */
    public static function tool(string $class): void
    {
        foreach ([...PanelServer::TOOLS, ...Panels::default()->getTools()] as $staff) {
            if (is_a($class, $staff, true)) {
                throw new PanelMisconfigured("The tool {$class} can't be in a named panel: it's the default panel's. Write one for this panel.");
            }
        }
    }

    /** @param  class-string<\Sunrice\Admin\Resources\Resource>  $class */
    public static function form(string $class, Form $form): Form
    {
        foreach ($form->getSchema() as $component) {
            self::fields($class, $component->fields());
        }

        return $form;
    }

    /** @param  class-string<\Sunrice\Admin\Resources\Resource>  $class */
    public static function table(string $class, Table $table): Table
    {
        foreach ($table->getActions() as $action) {
            self::fields($class, $action->getFields());
        }

        return $table;
    }

    /**
     * "Mine, or shared" and then "with this id" would be read as "mine, or
     * shared with this id": an or beside the other conditions undoes them.
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    public static function narrow(Builder $query, string $of): Builder
    {
        foreach (array_slice($query->getQuery()->wheres, 1) as $where) {
            if (is_array($where) && is_string($where['boolean'] ?? null) && str_starts_with($where['boolean'], 'or')) {
                throw new PanelMisconfigured("{$of}: put its orWhere() inside a where(fn (Builder \$query) => ...), or the conditions beside it don't hold.");
            }
        }

        return $query;
    }

    /**
     * @param  class-string<\Sunrice\Admin\Resources\Resource>  $class
     * @param  list<Field>  $fields
     */
    private static function fields(string $class, array $fields): void
    {
        foreach ($fields as $field) {
            $problem = $field->guardForNamedPanel();
            if ($problem !== null) {
                throw self::refused($class, "its field \"{$field->name}\" {$problem}");
            }
        }
    }

    private static function refused(string $class, string $why): PanelMisconfigured
    {
        return new PanelMisconfigured("The resource {$class} can't be in a named panel: {$why}.");
    }
}
