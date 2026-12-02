<?php

declare(strict_types=1);

namespace Sunrice\Admin\Settings;

use BackedEnum;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Support\Str;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Resources\Forms\Field;
use Sunrice\Admin\Resources\Forms\Form;
use Sunrice\Admin\Resources\Forms\Section;
use Sunrice\Admin\Support\Say;

/**
 * Settings commands for the same menu and edit forms the user can open.
 *
 * @internal
 *
 * @phpstan-type Item array{id: string, label: string, description?: string, group: string, icon: string, url: string}
 */
final class SettingsSearch
{
    public function __construct(private Panel $panel) {}

    /** @return list<Item> */
    public function find(Authorizable $user, string $query): array
    {
        $query = self::normalize($query);
        if (mb_strlen($query) < 2) {
            return [];
        }

        $words = explode(' ', $query);
        $sections = $this->panel->getSettings();
        $pages = $this->panel->getSettingsPages();
        $group = Say::it('Settings');
        $matches = [];
        $add = static function (string $id, string $label, string $url, ?string $context = null, string ...$terms) use ($query, $words, $group, &$matches): void {
            $normalizedLabel = self::normalize($label);
            $haystack = self::normalize(implode(' ', [$label, ...$terms]));
            if (array_any($words, fn (string $word): bool => ! str_contains($haystack, $word))) {
                return;
            }
            $score = match (true) {
                $normalizedLabel === $query => 4,
                str_contains($normalizedLabel, $query) => 3,
                array_all($words, fn (string $word): bool => str_contains($normalizedLabel, $word)) => 2,
                default => 1,
            };
            $matches[$id] = ['score' => $score, 'item' => [
                'id' => $id, 'label' => $label, 'group' => $group, 'icon' => 'settings', 'url' => $url,
            ] + ($context === null ? [] : ['description' => $context])];
        };

        foreach ($this->panel->settingsNavigation($user) as ['key' => $key, 'label' => $label, 'url' => $path]) {
            $url = Str::startsWith($path, ['http://', 'https://', '//']) ? $path : url($this->panel->getPath().'/'.ltrim($path, '/'));
            $add('page:'.$path, $label, $url);

            // Only registrations with a known form can contribute field metadata.
            if ($path !== 'settings/'.$key) {
                continue;
            }
            $section = $sections[$key] ?? null;
            $page = $pages[$key] ?? null;
            if ($section !== null && $section->allows($user)) {
                $form = $section->class::form(new Form);
                $fields = $section->fields($form);
            } elseif ($page !== null && $page['fields'] !== null && $user->can($page['permission'])) {
                $registered = ($page['fields'])();
                $section = new RegisteredSettings($registered->class, $page['permission']);
                $form = $registered->form;
                $fields = $section->fields($form);
            } else {
                continue;
            }

            $visible = $this->searchableFields($section, $fields);
            foreach ($form->getSchema() as $index => $component) {
                if (! $component->shownOn('edit')) {
                    continue;
                }
                $title = $component instanceof Section ? Say::it($component->getTitle()) : '';
                $context = $title === '' ? $label : $label.' · '.$title;
                $firstLink = null;
                foreach ($component->fields() as $field) {
                    if (! isset($visible[spl_object_id($field)])) {
                        continue;
                    }
                    $link = $page === null ? $url.'?field='.rawurlencode($field->name) : $url;
                    $firstLink ??= $link;
                    $terms = array_map(Say::it(...), $field->settingsSearchTerms());
                    // Email sign-in labels already in use also match the common OTP terminology.
                    if (preg_match('/\b(?:e-?mail(?:ed)? code|code(?: sent)? by e-?mail)\b/i', $field->getLabel()) === 1) {
                        $terms = [...$terms, 'email code', 'otp', 'one-time code', 'one-time password'];
                    }
                    $add("field:{$key}:{$field->name}", Say::it($field->getLabel()), $link, $context, ...$terms);
                }
                if ($title !== '' && $firstLink !== null) {
                    $add("section:{$key}:{$index}", $title, $firstLink, $label);
                }
            }
        }

        uasort($matches, fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return array_column(array_slice($matches, 0, 10), 'item');
    }

    /**
     * @param  list<Field>  $fields
     * @return array<int, true> searchable fields by object ID
     */
    private function searchableFields(RegisteredSettings $section, array $fields): array
    {
        $encrypted = [];
        foreach (SettingsStore::properties($section->class) as $property) {
            if (SettingsStore::isEncrypted($property)) {
                $encrypted[$property->getName()] = true;
            }
        }
        $safe = [];
        foreach ($fields as $field) {
            if (! isset($encrypted[$field->name]) && ! $field->keepsValueWhenEmpty() && ! in_array($field->type(), ['hidden', 'password', 'secret'], true)) {
                $safe[$field->name] = $field;
            }
        }

        $current = null;
        $visible = [];
        foreach ($safe as $field) {
            $condition = $field->visibilityCondition();
            if ($condition !== null) {
                $other = $safe[$condition['field']] ?? null;
                if ($other === null || ($condition['changed'] ?? false)) {
                    continue;
                }
                $current ??= $section->load()->toArray();
                $value = SettingsFields::initialValue($other, $current[$other->name]);
                if (! self::matchesCondition($value, $condition['value'])) {
                    continue;
                }
            }
            $visible[spl_object_id($field)] = true;
        }

        return $visible;
    }

    /** Match the visibility check in the form renderer (lib/show-when.ts). */
    private static function matchesCondition(mixed $value, string|int|bool|null $expected): bool
    {
        $value = $value instanceof BackedEnum ? $value->value : $value;
        if ($expected === null) {
            return ! in_array($value, [null, false, '', []], true);
        }
        $asText = static fn (mixed $value): string => match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => '',
        };

        return is_array($value)
            ? in_array($asText($expected), array_map($asText, $value), true)
            : $asText($value) === $asText($expected);
    }

    private static function normalize(string $text): string
    {
        // Keep letters in scripts Str::ascii() does not transliterate.
        return trim(preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', mb_strtolower($text)) ?? '');
    }
}
