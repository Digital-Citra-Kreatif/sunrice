<?php

declare(strict_types=1);

namespace Sunrice\Admin\Resources;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;
use Illuminate\Validation\ValidationRuleParser;
use Illuminate\Validation\Validator;
use ReflectionMethod;
use Sunrice\Admin\Ai\PanelServer;
use Sunrice\Admin\Ai\Tool;
use Sunrice\Admin\Exceptions\PanelMisconfigured;
use Sunrice\Admin\Panels;
use Sunrice\Admin\Resources\Forms\Field;
use Sunrice\Admin\Resources\Forms\Form;
use Sunrice\Admin\Resources\Forms\RelationSelect;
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
        $model = new ($class::model());
        foreach ($form->getSchema() as $component) {
            self::fields($class, $component->fields());
            foreach ($component->fields() as $field) {
                // The fields for relations are narrowed by their own query().
                if (! $field instanceof RelationSelect && $field->readsAttribute() && self::isRelation($model, $field->name)) {
                    throw self::refused($class, "its field \"{$field->name}\" reads a related record, which the person may not be allowed to see: use a relation field, or ->loadUsing() that checks it");
                }
            }
        }

        return $form;
    }

    /** @param  class-string<\Sunrice\Admin\Resources\Resource>  $class */
    public static function table(string $class, Table $table): Table
    {
        $model = new ($class::model());
        foreach ($table->getColumns() as $column) {
            if ($column->readsAttribute() && ($column->relation() !== null || self::isRelation($model, $column->name))) {
                throw self::refused($class, "its column \"{$column->name}\" reads a related record, which the person may not be allowed to see: give it ->state() that checks it");
            }
        }
        foreach ($table->getFilters() as $filter) {
            if (str_contains($filter->name, '.') && ! $filter->hasQuery()) {
                throw self::refused($class, "its filter \"{$filter->name}\" looks in another table: give it a ->query() that keeps to what the person may see");
            }
        }
        if (str_contains($table->getDefaultSort(), '.')) {
            throw self::refused($class, "its default sort \"{$table->getDefaultSort()}\" is not one of the record's own attributes");
        }
        foreach ($table->getActions() as $action) {
            self::fields($class, $action->getFields());
        }

        return $table;
    }

    /**
     * Whether a rule, or one within it, looks a value up in a table: "unique"
     * and "exists", as Laravel reads them. One that a closure gives is known
     * only once there is input (see input()); what a rule class of the app's
     * own does, never.
     */
    public static function looksUp(mixed $rule): bool
    {
        if (is_string($rule)) {
            // A pattern's own "|" separates nothing. What follows one in a string of rules, input() sees.
            $rules = preg_match('/^(not_)?regex:/i', $rule) === 1 ? [$rule] : explode('|', $rule);

            return Arr::first($rules, fn (string $one): bool => self::isLookup(ValidationRuleParser::parse($one))) !== null;
        }
        if (is_array($rule)) {
            return (is_string($rule[0] ?? null) && self::isLookup(ValidationRuleParser::parse($rule))) || Arr::first($rule, self::looksUp(...)) !== null;
        }
        if ($rule instanceof Unique || $rule instanceof Exists) {
            return true;
        }

        // Rule::when(), Rule::anyOf(), Password, File and Email keep other rules in these.
        return is_object($rule) && Arr::first((array) $rule, fn (mixed $value, int|string $property): bool => preg_match('/(^|\0)(rules|defaultRules|customRules)$/', (string) $property) === 1 && self::looksUp($value)) !== null;
    }

    /** The rules for what a person sent, as Laravel worked them out for it, before any of them runs. */
    public static function input(Validator $validator): Validator
    {
        foreach (Panels::named() === null ? [] : $validator->getRules() as $name => $rules) {
            if (self::looksUp($rules)) {
                throw new PanelMisconfigured("The field \"{$name}\" can't be in a named panel: it ".Field::LOOKS_UP);
            }
        }

        return $validator;
    }

    /** @param  array<mixed>  $parsed  a rule's name and what it's given */
    private static function isLookup(array $parsed): bool
    {
        return is_string($parsed[0] ?? null) && in_array(strtolower($parsed[0]), ['unique', 'exists'], true) && ($parsed[1] ?? []) !== [];
    }

    /** Whether getAttribute() would give related records. */
    private static function isRelation(Model $model, string $name): bool
    {
        return $model->isRelation($name) && ! method_exists(Model::class, $name);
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
