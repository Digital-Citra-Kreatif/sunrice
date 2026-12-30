<?php

declare(strict_types=1);

namespace Sunrice\Admin\Actions\Resources;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Sunrice\Admin\Resources\EditVersion;
use Sunrice\Admin\Resources\Forms\Field;
use Sunrice\Admin\Resources\Forms\Toggle;
use Sunrice\Admin\Resources\NamedPanelRules;
use Sunrice\Admin\Resources\RegisteredResource;
use Sunrice\Admin\Support\RuleMessages;
use Sunrice\Admin\Support\Say;

/**
 * Validates a resource's form input and writes it to the record: only the
 * form's (enabled) fields, in a transaction. The screens and the AI tools
 * use it, so both validate and write the same way. Authorize first.
 *
 * @internal
 */
final class SaveRecord
{
    /**
     * @param  array<mixed>  $input
     * @param  Closure(): Model  $reloadAuthorized  reload through the resource's query and policy
     * @return array{Model, list<string>}
     */
    public function updateFromEditor(RegisteredResource $resource, Model $record, array $input, string $version, Closure $reloadAuthorized): array
    {
        $saved = $resource->write(fn (): ?array => $record->getConnection()->transaction(function () use ($resource, $record, $input, $version, $reloadAuthorized): ?array {
            // Lock just the model row, so a resource's custom query can still use joins.
            $locked = $record->newModelQuery()->whereKey($record->getKey())->lockForUpdate()
                ->toBase()->first([$record->getQualifiedKeyName()]);
            if ($locked === null) {
                return null;
            }

            $current = $reloadAuthorized();
            $values = EditVersion::values($resource->form()->fields('edit', $current), $current);
            if ($current->getKey() !== $record->getKey() || ! hash_equals(EditVersion::of($resource, $current, $values), $version)) {
                return null;
            }

            return [$current, $this->handle($resource, $current, $input, 'edit')];
        }));
        if ($saved === null) {
            throw ValidationException::withMessages([
                EditVersion::HEADER => __('This record changed after you opened it. Copy your edits before reloading to see the saved record.'),
            ]);
        }

        return $saved;
    }

    /**
     * @param  array<mixed>  $input  the form's values (anything else is ignored)
     * @param  'create'|'edit'  $operation
     * @return list<string> the fields that changed
     *
     * @throws ValidationException
     */
    public function handle(RegisteredResource $resource, Model $record, array $input, string $operation): array
    {
        // Disabled fields are shown, never validated or written.
        $current = $record->exists ? $record : null;
        $fields = array_values(array_filter(
            $resource->form()->fields($operation, $current),
            fn (Field $field) => ! $field->isDisabled($current),
        ));
        $rules = [];
        $attributes = [];
        foreach ($fields as $field) {
            $rules[$field->name] = $field->validationRules($record);
            $attributes[$field->name] = Say::it($field->getLabel());
            foreach ($field->nestedRules() as $path => $nested) {
                $rules[$path] = $nested;
                $attributes[$path] = Say::it($field->getLabel());
            }
        }
        /** @var array<string, mixed> $validated */
        $validated = NamedPanelRules::input(Validator::make($input, $rules, RuleMessages::all(), $attributes))->validate();
        $resource->class::validateRecord($record, $input, $operation);
        foreach ($fields as $field) {
            if (array_key_exists($field->name, $validated)) {
                $validated[$field->name] = $field->dehydrate($validated[$field->name]);
            }
        }

        // Only declared fields are written, whatever else the request sends.
        $present = array_values(array_filter($fields, fn (Field $field) => array_key_exists($field->name, $validated) || $field instanceof Toggle));
        $before = $record->exists ? array_map(fn (Field $field) => json_encode($field->formValue($record)), $present) : [];
        $resource->write(fn () => $record->getConnection()->transaction(function () use ($record, $present, $validated): void {
            foreach ($present as $field) {
                if (! $field->isSavedAfterRecord()) {
                    $field->fill($record, $validated[$field->name] ?? null);
                }
            }
            $record->save();
            foreach ($present as $field) {
                if ($field->isSavedAfterRecord()) {
                    $field->saveAfterRecord($record, $validated[$field->name] ?? null);
                }
            }
        }));

        // Values aren't logged, only which fields changed; a new password or
        // secret counts as a change.
        $changed = [];
        foreach ($present as $index => $field) {
            $value = $validated[$field->name] ?? null;
            if ($field->isRecorded() && ($field->keepsValueWhenEmpty() ? ($value !== null && $value !== '') : ($before[$index] ?? null) !== json_encode($field->formValue($record)))) {
                $changed[] = $field->name;
            }
        }

        return $changed;
    }
}
