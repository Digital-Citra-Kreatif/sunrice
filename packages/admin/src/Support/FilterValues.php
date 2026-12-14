<?php

declare(strict_types=1);

namespace Sunrice\Admin\Support;

/**
 * The values a list filter was given in the query string: one (`?source=ai`),
 * several separated by commas (`?source=ai,admin`) or several as an array
 * (`?source[]=ai&source[]=admin`). Trimmed, without empties or repeats, at
 * most MAX of them.
 *
 * @internal
 */
final class FilterValues
{
    public const MAX = 100;

    /**
     * @param  (callable(string): bool)|null  $whole  whether a string is a value as it is, commas and all (it isn't split then)
     * @return list<string>
     */
    public static function from(mixed $raw, ?callable $whole = null): array
    {
        if (is_string($raw)) {
            $raw = $whole !== null && $whole(trim($raw)) ? [$raw] : explode(',', $raw);
        }
        if (! is_array($raw)) {
            return [];
        }
        $values = [];
        foreach ($raw as $value) {
            if (is_int($value)) {
                $value = (string) $value;
            }
            if (is_string($value) && trim($value) !== '' && ! in_array(trim($value), $values, true)) {
                $values[] = trim($value);
            }
            if (count($values) >= self::MAX) {
                break;
            }
        }

        return $values;
    }
}
