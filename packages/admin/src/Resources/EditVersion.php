<?php

declare(strict_types=1);

namespace Sunrice\Admin\Resources;

use Illuminate\Database\Eloquent\Model;
use Sunrice\Admin\Resources\Forms\Field;

/** @internal The saved state the resource editor saw. */
final class EditVersion
{
    public const HEADER = 'X-Sunrice-Edit-Version';

    /** @param  array<string, mixed>  $values */
    public static function of(RegisteredResource $resource, Model $record, array $values): string
    {
        $attributes = $record->getRawOriginal();
        ksort($attributes);
        ksort($values);
        $key = config('app.key');

        $encodedValues = json_encode($values, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return hash_hmac('sha256', serialize([$resource->key(), $attributes, $encodedValues]), is_string($key) ? $key : '');
    }

    /**
     * @param  list<Field>  $fields
     * @return array<string, mixed>
     */
    public static function values(array $fields, ?Model $record): array
    {
        $values = [];
        foreach ($fields as $field) {
            $values[$field->name] = $field->formValue($record);
        }

        return $values;
    }
}
