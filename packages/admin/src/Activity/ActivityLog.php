<?php

declare(strict_types=1);

namespace Sunrice\Admin\Activity;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Sunrice\Admin\Events\ActivityRecorded;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Panels;
use Sunrice\Admin\Users\Impersonation;
use Throwable;

/**
 * Writes the activity log: who created, changed or deleted what in the
 * panel. The panel records its own screens (resources, users, roles,
 * settings, media); plugins and apps record theirs:
 *
 *     app(ActivityLog::class)->record('refunded', 'order', $order, "Order #{$order->number}", ['note' => 'Damaged']);
 *
 * Each line keeps who did it (the signed-in user's name as it was) and
 * where it came from: "admin", "ai" (an AI agent, with its token's name),
 * "system" (the console or the queue) or "security". Changes made by
 * nobody signed in outside the console (a visitor) aren't recorded. Made
 * in a named panel, they're "admin" with the panel's id in `via`, and an
 * AI agent's there have that id in their properties (Activity::panelId()).
 * Within one request, several "updated" lines for the same thing become
 * one. Values aren't stored, only which fields changed. While someone
 * impersonates a user, the line is that user's, with who really did it in
 * its properties (`impersonator`: id and name).
 *
 * @api
 */
final class ActivityLog
{
    public const SOURCES = ['admin', 'ai', 'system', 'security'];

    private int $paused = 0;

    private bool $afterCommit = false;

    /** @var array{0: string, 1: string|null}|null */
    private ?array $source = null;

    /** @var array<string, Activity> this request's "created"/"updated" lines by subject, for merging */
    private array $written = [];

    /** The request $written belongs to (the service may outlive one: a queue worker, tests). */
    private ?string $request = null;

    /** Where a request keeps its id (set on first use: object ids are reused, this never is). */
    public const REQUEST_ID = 'sunrice.request_id';

    /**
     * @param  Model|string|int|null  $subject  the model, or its id
     * @param  array<string, mixed>  $properties  e.g. ['changed' => ['name', 'price'], 'note' => '…']
     */
    public function record(string $action, string $subjectType, Model|string|int|null $subject = null, ?string $label = null, array $properties = []): ?Activity
    {
        if (! $this->enabled()) {
            return null;
        }
        $source = $this->resolveSource();
        if ($source === null) {
            return null;
        }
        $user = $this->user();
        // Done while impersonating: who really did it goes with the line. A named panel's user is signed in themselves.
        $impersonator = app()->bound(Panel::class) && Panels::named() === null ? app(Impersonation::class)->impersonator() : null;
        if ($impersonator !== null) {
            $properties['impersonator'] = $impersonator;
        }
        if ($source[0] === 'ai' && ($panel = Panels::named()) !== null) {
            $properties['panel'] = $panel->getId();
        }
        $subjectId = $subject instanceof Model ? $subject->getKey() : $subject;
        $subjectId = is_scalar($subjectId) ? Str::limit((string) $subjectId, 64, '') : null;
        $write = fn (): ?Activity => $this->write($action, $subjectType, $subjectId, $label, $properties, $source, $user);
        if ($this->afterCommit) {
            DB::afterCommit($write);

            return null;
        }

        return $write();
    }

    /**
     * @param  array<string, mixed>  $properties
     * @param  array{0: string, 1: string|null}  $source
     * @param  array{0: string, 1: string}|null  $user
     */
    private function write(string $action, string $subjectType, ?string $subjectId, ?string $label, array $properties, array $source, ?array $user): ?Activity
    {
        try {
            $requestId = self::requestId();
            if ($this->request !== $requestId) {
                $this->request = $requestId;
                $this->written = [];
            }
            $key = "{$subjectType}:{$subjectId}";
            $previous = $subjectId === null ? null : ($this->written[$key] ?? null);
            if ($previous !== null && $action === 'updated' && in_array($previous->action, ['created', 'updated'], true)) {
                $previous->properties = self::merge($previous->properties ?? [], $properties);
                $previous->subject_label = $label === null ? $previous->subject_label : Str::limit($label, 250, '');
                $previous->save();

                return $previous;
            }

            $activity = Activity::query()->create([
                'source' => $source[0],
                'via' => $source[1] === null ? null : Str::limit($source[1], 100, ''),
                'user_id' => $user === null ? null : Str::limit((string) $user[0], 64, ''),
                'user_name' => $user[1] ?? null,
                'action' => Str::limit($action, 60, ''),
                'subject_type' => Str::limit($subjectType, 60, ''),
                'subject_id' => $subjectId,
                'subject_label' => $label === null ? null : Str::limit($label, 250, ''),
                'properties' => $properties === [] ? null : $properties,
                'ip_address' => $source[0] === 'system' ? null : request()->ip(),
                'created_at' => now(),
            ]);
            if ($subjectId !== null && in_array($action, ['created', 'updated'], true)) {
                $this->written[$key] = $activity;
            }
            ActivityRecorded::dispatch($activity);

            return $activity;
        } catch (Throwable $e) {
            // The log must never break what it records.
            Log::warning('Sunrice: could not write the activity log: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Record that `$model` changed, with the names of the fields that did.
     * Nothing is written when nothing changed.
     *
     * @param  list<string>  $changed
     */
    public function updated(string $subjectType, Model $model, ?string $label, array $changed): ?Activity
    {
        return $changed === [] ? null : $this->record('updated', $subjectType, $model, $label, ['changed' => array_values(array_unique($changed))]);
    }

    /**
     * Run something without logging it (imports, seeding).
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function withoutLogging(Closure $callback): mixed
    {
        $this->paused++;
        try {
            return $callback();
        } finally {
            $this->paused--;
        }
    }

    /**
     * Run something as coming from another source than the admin, e.g. an
     * AI agent's tool call: withSource('ai', 'Claude Desktop', fn () => …).
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function withSource(string $source, ?string $via, Closure $callback): mixed
    {
        $previous = $this->source;
        $this->source = [$source, $via];
        try {
            return $callback();
        } finally {
            $this->source = $previous;
        }
    }

    /**
     * @internal What `$callback` records in a transaction is written once
     * that is committed, and never when it's undone (RegisteredResource::attempt()).
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function afterCommit(Closure $callback): mixed
    {
        $previous = $this->afterCommit;
        $this->afterCommit = true;
        try {
            return $callback();
        } finally {
            $this->afterCommit = $previous;
        }
    }

    public function enabled(): bool
    {
        return $this->paused === 0 && config('sunrice-admin.activity.enabled', true) !== false;
    }

    /** The current request's own id, given on first use. */
    private static function requestId(): string
    {
        $request = request();
        $id = $request->attributes->get(self::REQUEST_ID);
        if (! is_string($id)) {
            $id = (string) Str::uuid();
            $request->attributes->set(self::REQUEST_ID, $id);
        }

        return $id;
    }

    /**
     * Where what's being done now comes from: "admin" (someone signed in
     * to the panel), "ai" (an AI agent), "system" (the console, the queue
     * or the scheduler: imports and installs too), "security", or "site"
     * (nobody signed in outside the console: a visitor). Events carry it
     * (`$event->source`, see Events\RecordsActor).
     */
    public function currentSource(): string
    {
        return $this->resolveSource()[0] ?? 'site';
    }

    /**
     * The signed-in user (on the panel's guard) doing what's being done
     * now; an AI agent acts as its token's user. Null for a visitor, the
     * console or the scheduler.
     */
    public function currentUser(): ?Authenticatable
    {
        $guard = app()->bound(Panel::class) ? app(Panel::class)->getGuard() : null;
        $user = auth($guard)->user();

        return $user instanceof Authenticatable ? $user : null;
    }

    /** @return array{0: string, 1: string|null}|null */
    private function resolveSource(): ?array
    {
        if ($this->source !== null) {
            return $this->source;
        }
        if ($this->user() !== null) {
            // Someone signed in to a named panel: with its id.
            return ['admin', Panels::named()?->getId()];
        }

        return app()->runningInConsole() ? ['system', null] : null;
    }

    /** @return array{0: string, 1: string}|null the signed-in user's id and name */
    private function user(): ?array
    {
        $user = $this->currentUser();
        if ($user === null) {
            return null;
        }
        $id = $user->getAuthIdentifier();
        $name = data_get($user, 'name') ?? data_get($user, 'email');

        return [is_scalar($id) ? (string) $id : '', is_string($name) && $name !== '' ? Str::limit($name, 250, '') : 'User #'.(is_scalar($id) ? $id : '?')];
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @return array<string, mixed>
     */
    private static function merge(array $old, array $new): array
    {
        $changed = array_filter([...(is_array($old['changed'] ?? null) ? $old['changed'] : []), ...(is_array($new['changed'] ?? null) ? $new['changed'] : [])], 'is_string');

        return [...$old, ...$new, ...($changed === [] ? [] : ['changed' => array_values(array_unique($changed))])];
    }
}
