<?php

declare(strict_types=1);

namespace Sunrice\Admin\Resources\Tables;

use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Sunrice\Admin\Support\Say;
use UnitEnum;

/**
 * A column of a resource's list. The name is an attribute, or a
 * relationship's attribute ("category.name", eager loaded; for a to-many
 * relationship like "roles.name", the values joined with commas). Values
 * are formatted on the server; the list only shows them. In a named panel
 * a column can't read a relationship: give it a state() that checks what
 * the person may see.
 *
 *     Column::make('name')->searchable()->sortable();
 *     Column::make('active')->boolean();
 *     Column::make('status')->badge(['paid' => 'success', 'late' => 'destructive']);
 *     Column::make('created_at')->date();
 *
 * @api
 */
final class Column
{
    private string $label;

    /** @var (Closure(string|int|float|bool|null): (string|int|float|bool|null))|null */
    private ?Closure $format = null;

    private bool $sortable = false;

    private bool $searchable = false;

    private string $display = 'text';

    /** What a badge can look like: the names of the Badge component's status colours. */
    private const BADGES = ['success', 'warning', 'secondary', 'destructive', 'outline'];

    /** @var string|array<array-key, string> */
    private string|array $badge = 'secondary';

    private ?string $dateFormat = null;

    /** @var (Closure(Model): (string|int|float|bool|null))|null */
    private ?Closure $state = null;

    private function __construct(public readonly string $name)
    {
        $this->label = Str::headline(str_replace('.', ' ', $name));
    }

    public static function make(string $name): self
    {
        if (preg_match('/^[a-z_][a-z0-9_]*(\.[a-z_][a-z0-9_]*)?$/i', $name) !== 1) {
            throw new InvalidArgumentException("Column \"{$name}\": use an attribute (\"name\") or a relationship's attribute (\"category.name\").");
        }

        return new self($name);
    }

    public function label(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    /** Sortable by clicking its header (attributes of the model itself only). */
    public function sortable(bool $sortable = true): self
    {
        if ($sortable && ($this->relation() !== null || $this->state !== null)) {
            throw new InvalidArgumentException("Column \"{$this->name}\": only the model's own attributes can be sorted.");
        }
        $this->sortable = $sortable;

        return $this;
    }

    /** Included in the list's search box. */
    public function searchable(bool $searchable = true): self
    {
        if ($searchable && $this->state !== null) {
            throw new InvalidArgumentException("Column \"{$this->name}\": a worked-out column can't be searched.");
        }
        $this->searchable = $searchable;

        return $this;
    }

    /**
     * Shown as a badge: neutral, in one colour (->badge('outline')), or in a colour per value, by the
     * value before format() (an enum's value): ->badge(['paid' => 'success', 'late' => 'destructive']).
     * A value not named is neutral. The names are the Badge component's: success, warning, secondary
     * (neutral), destructive and outline.
     *
     * @param  string|array<array-key, string>  $variant
     */
    public function badge(string|array $variant = 'secondary'): self
    {
        foreach ((array) $variant as $name) {
            if (! in_array($name, self::BADGES, true)) {
                throw new InvalidArgumentException("Column \"{$this->name}\": a badge is ".implode(', ', self::BADGES).", not \"{$name}\".");
            }
        }
        $this->display = 'badge';
        $this->badge = $variant;

        return $this;
    }

    public function boolean(): self
    {
        $this->display = 'boolean';

        return $this;
    }

    /**
     * A value worked out from the record rather than read from an attribute:
     * ->state(fn (Order $order) => $order->lines_count > 10). Keep it free of
     * queries (eager load, or work out what you need once). Not sortable or searchable.
     *
     * @param  Closure(Model): (string|int|float|bool|null)  $state
     */
    /**
     * Show the value differently, keeping sorting and search on the stored
     * one: ->format(fn (string $name) => Str::headline($name)). Gets the
     * value as it would be shown (null, a string, a number …).
     *
     * @param  Closure(string|int|float|bool|null): (string|int|float|bool|null)  $format
     */
    public function format(Closure $format): self
    {
        $this->format = $format;

        return $this;
    }

    public function state(Closure $state): self
    {
        $this->state = $state;
        $this->sortable = false;
        $this->searchable = false;

        return $this;
    }

    /** Format dates: ->date() ("19 Oct 2026"), ->date('d/m/Y H:i'). */
    public function date(string $format = 'j M Y'): self
    {
        $this->dateFormat = $format;

        return $this;
    }

    /** @internal Whether it shows what the record or a related one holds, not a ->state(). */
    public function readsAttribute(): bool
    {
        return $this->state === null;
    }

    public function isSortable(): bool
    {
        return $this->sortable;
    }

    public function isSearchable(): bool
    {
        return $this->searchable;
    }

    /** The relationship to eager load ("category" for "category.name"), if any. */
    public function relation(): ?string
    {
        return str_contains($this->name, '.') ? explode('.', $this->name, 2)[0] : null;
    }

    /** The attribute on the model or the related model. */
    public function attribute(): string
    {
        return str_contains($this->name, '.') ? explode('.', $this->name, 2)[1] : $this->name;
    }

    /** The value shown for a record. */
    public function value(Model $record): string|int|float|bool|null
    {
        return $this->cell($record)[0];
    }

    /**
     * @internal The value shown for a record, and its badge's colour (null for the neutral one and without a badge).
     *
     * @return array{string|int|float|bool|null, string|null}
     */
    public function cell(Model $record): array
    {
        $value = $this->rawValue($record);
        $badge = match (true) {
            $this->display !== 'badge' || $value === null => null,
            is_string($this->badge) => $this->badge,
            default => $this->badge[is_bool($value) ? (int) $value : (string) $value] ?? null,
        };

        return [$this->format === null ? $value : ($this->format)($value), $badge === 'secondary' ? null : $badge];
    }

    private function rawValue(Model $record): string|int|float|bool|null
    {
        if ($this->state !== null) {
            $state = ($this->state)($record);

            return $this->display === 'boolean' ? (bool) $state : $state;
        }
        $relation = $this->relation();
        $related = $relation === null ? null : $record->getRelationValue($relation);
        $value = match (true) {
            $relation === null => $record->getAttribute($this->name),
            $related instanceof Collection => $related->map(fn (Model $item) => $item->getAttribute($this->attribute()))
                ->filter(fn (mixed $v) => is_scalar($v) && $v !== '')->implode(', '),
            $related instanceof Model => $related->getAttribute($this->attribute()),
            default => null,
        };

        return match (true) {
            $value === null => null,
            $value instanceof DateTimeInterface => $value->format($this->dateFormat ?? 'Y-m-d H:i'),
            $value instanceof \BackedEnum => $value->value,
            $value instanceof UnitEnum => $value->name,
            $this->display === 'boolean' => (bool) $value,
            is_bool($value), is_int($value), is_float($value), is_string($value) => $value,
            $value instanceof \Stringable => (string) $value,
            default => json_encode($value) ?: null,
        };
    }

    /** @return array{name: string, label: string, sortable: bool, display: string} */
    public function toArray(): array
    {
        return ['name' => $this->name, 'label' => Say::it($this->label), 'sortable' => $this->sortable, 'display' => $this->display];
    }
}
