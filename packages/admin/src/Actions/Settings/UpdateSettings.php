<?php

declare(strict_types=1);

namespace Sunrice\Admin\Actions\Settings;

use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Sunrice\Admin\Resources\Forms\Field;
use Sunrice\Admin\Resources\Forms\Toggle;
use Sunrice\Admin\Settings\RegisteredSettings;
use Sunrice\Admin\Settings\Settings;
use Sunrice\Admin\Support\RuleMessages;
use Sunrice\Admin\Support\Say;

/**
 * Validates a settings section's form input and saves it (SaveSettings):
 * only the form's fields; an empty secret keeps its value. The Settings
 * page and the AI tools use it. Authorize first.
 *
 * @internal
 */
final class UpdateSettings
{
    public function __construct(private SaveSettings $save) {}

    /**
     * `$beforeSave` gets the validated values and the current ones, before
     * anything is saved (the AI tools back up code there; it may throw).
     *
     * @param  array<mixed>  $input
     * @param  (Closure(array<string, mixed>, array<string, mixed>): void)|null  $beforeSave
     * @return list<string> the settings that changed
     *
     * @throws ValidationException
     */
    public function handle(RegisteredSettings $section, array $input, ?Closure $beforeSave = null): array
    {
        $settings = $section->load();
        $values = self::values($settings, $section->fields(), $input);
        if ($beforeSave !== null) {
            $beforeSave($values, $settings->toArray());
        }

        return $this->save->handle($settings, $values);
    }

    /**
     * The input for these fields of the section, validated and made the
     * properties' values (what SaveSettings takes): only these fields, and
     * not an empty secret (it keeps its value).
     *
     * @param  list<Field>  $fields
     * @param  array<mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function values(Settings $settings, array $fields, array $input): array
    {
        $current = $settings->toArray();
        $fields = array_values(array_filter($fields, fn (Field $field) => ! $field->isDisabled(null)));

        $rules = [];
        $attributes = [];
        foreach ($fields as $field) {
            $fieldRules = $field->validationRules(null);
            // A secret that is already set may be left empty.
            if ($field->keepsValueWhenEmpty() && $current[$field->name] !== null && $current[$field->name] !== '') {
                $fieldRules = array_map(fn (string|object $rule) => $rule === 'required' ? 'nullable' : $rule, $fieldRules);
            }
            $rules[$field->name] = $fieldRules;
            $attributes[$field->name] = Say::it($field->getLabel());
            foreach ($field->nestedRules() as $path => $nested) {
                $rules[$path] = $nested;
                $attributes[$path] = Say::it($field->getLabel());
            }
        }
        /** @var array<string, mixed> $validated */
        $validated = Validator::make($input, $rules, RuleMessages::all(), $attributes)->validate();

        // Only the form's fields are written; empty secrets keep their value.
        $values = [];
        foreach ($fields as $field) {
            $value = $validated[$field->name] ?? null;
            if ((! array_key_exists($field->name, $validated) && ! $field instanceof Toggle) || ($field->keepsValueWhenEmpty() && ($value === null || $value === ''))) {
                continue;
            }
            $values[$field->name] = $field instanceof Toggle ? (bool) $value : $field->dehydrate($value);
        }

        return $values;
    }
}
