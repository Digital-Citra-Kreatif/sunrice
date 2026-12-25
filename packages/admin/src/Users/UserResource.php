<?php

declare(strict_types=1);

namespace Sunrice\Admin\Users;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Spatie\Permission\Traits\HasRoles;
use Sunrice\Admin\Actions\Ai\RevokeAiTokens;
use Sunrice\Admin\Actions\Permissions\SyncPermissions;
use Sunrice\Admin\Actions\Users\DeleteUser;
use Sunrice\Admin\Actions\Users\InviteUser;
use Sunrice\Admin\Actions\Users\StartImpersonation;
use Sunrice\Admin\Activity\Activity;
use Sunrice\Admin\Ai\AiToken;
use Sunrice\Admin\Auth\LoginThrottle;
use Sunrice\Admin\Exceptions\PanelMisconfigured;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Panels;
use Sunrice\Admin\Resources\Forms\CheckboxList;
use Sunrice\Admin\Resources\Forms\Field;
use Sunrice\Admin\Resources\Forms\Form;
use Sunrice\Admin\Resources\Forms\Password;
use Sunrice\Admin\Resources\Forms\Secret;
use Sunrice\Admin\Resources\Forms\Section;
use Sunrice\Admin\Resources\Forms\Select;
use Sunrice\Admin\Resources\Forms\TextInput;
use Sunrice\Admin\Resources\Forms\Toggle;
use Sunrice\Admin\Resources\Resource;
use Sunrice\Admin\Resources\Tables\Action;
use Sunrice\Admin\Resources\Tables\ActionFailed;
use Sunrice\Admin\Resources\Tables\Column;
use Sunrice\Admin\Resources\Tables\Filter;
use Sunrice\Admin\Resources\Tables\Table;
use Sunrice\Admin\Security\AccountGuard;
use Sunrice\Admin\Security\SecurityLog;
use Sunrice\Admin\Support\Card;
use Sunrice\Admin\Support\Say;
use WeakMap;

/**
 * The panel's Users screen: the users of the panel's guard, their
 * passwords and roles. Its permissions are "sunrice.users.view" …; on top
 * of them, PermissionRank decides whom each user may manage and which
 * roles they may give out. Everyone may edit their own name, email and
 * password; nobody can delete their own account or change their own
 * roles here.
 *
 * Deleting a user goes through DeleteUser: the row's, the edit page's
 * and bulk Delete ask what happens to what they own.
 *
 * Extend it to change the form or the list, and register yours with
 * `$panel->userResource(MyUserResource::class)`.
 *
 * @api
 */
class UserResource extends Resource
{
    /** @var WeakMap<Request, array<string, string>>|null heirs(), by request */
    private static ?WeakMap $heirs = null;

    public static function model(): string
    {
        $model = app(Panel::class)->getUserModel();
        if (! in_array(HasRoles::class, class_uses_recursive($model), true)) {
            throw new PanelMisconfigured("The user model {$model} needs the ".HasRoles::class.' trait for the panel\'s roles.');
        }

        return $model;
    }

    public static function key(): string
    {
        return 'users';
    }

    public static function label(): string
    {
        return 'Users';
    }

    public static function singularLabel(): string
    {
        return 'User';
    }

    public static function navigationGroup(): ?string
    {
        return 'Administration';
    }

    public static function navigationIcon(): string
    {
        return 'users';
    }

    public static function navigationSort(): int
    {
        return 900;
    }

    public static function query(): Builder
    {
        return parent::query()->with(['roles.permissions', 'permissions']);
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Section::make('Account')->columns(2)->schema([
                TextInput::make('name')->required(),
                TextInput::make('email')->email()->required()->unique(),
                // Creating: a password, or none and an invitation to choose one.
                Password::make('password')->onlyOnCreate()->confirmed()->span(2)
                    ->rules([new PasswordOrInvitation])
                    ->help('Or leave it empty and email them an invitation to choose their own.'),
                Toggle::make('invite')->label('Email an invitation')->onlyOnCreate()->span(2)
                    ->help('A link to choose their password, sent to their email address. It works for as long as password reset links do.')
                    ->saveUsing(function (Model $user, mixed $invite): void {
                        if (filter_var($invite, FILTER_VALIDATE_BOOL)) {
                            $actor = auth(app(Panel::class)->getGuard())->user();
                            app(InviteUser::class)->handle($user, $actor instanceof Model ? $actor : null);
                        }
                    }),
                Password::make('password')->onlyOnEdit()->confirmed()->span(2)
                    ->help('Leave it empty to keep the current password.')
                    ->saveUsing(function (Model $user, mixed $value): void {
                        if (is_string($value) && $value !== '') {
                            $user->forceFill(['password' => Hash::make($value), 'remember_token' => Str::random(60)])->save();
                            app(AccountGuard::class)->signOutEverywhere($user, record: false);
                        }
                    }),
                Secret::make('current_password')
                    ->label('Current password')
                    ->onlyOnEdit()
                    ->span(2)
                    ->maxLength(255)
                    ->visible(fn (?Model $user): bool => $user !== null && static::isCurrentUser($user))
                    ->recorded(false)
                    ->help('Needed to change your email address or password.')
                    ->saveUsing(static function (): void {}),
            ]),
            Section::make('Roles')->description('What this person can do in the panel.')->schema([
                static::rolesField(),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Column::make('name')->searchable()->sortable(),
                Column::make('email')->searchable()->sortable(),
                Column::make('roles.name')->label('Roles')->badge()
                    ->state(fn (Model $user) => implode(', ', array_map(fn (Model $role) => RoleResource::displayName(static::name($role)), [...static::rolesOf($user)]))),
                Column::make('locked')->state(fn (Model $user) => app(AccountGuard::class)->isLocked($user))->boolean(),
                Column::make('created_at')->label('Created')->date()->sortable(),
            ])
            ->filters([
                Filter::make('role')->options(fn () => static::roles()->mapWithKeys(fn (Model $role) => [static::name($role) => RoleResource::displayName(static::name($role))])->all())
                    ->query(fn (Builder $query, string $role) => $query->whereRelation('roles', 'name', $role)),
            ])
            ->actions([
                static::impersonateAction(),
                Action::make('sign-out')->label('Sign out everywhere')
                    ->confirm('End all of this user\'s sessions? They can log in again with their password.')
                    ->handle(function (Model $user): string {
                        static::refuseWhileImpersonating($user);
                        $deleted = app(AccountGuard::class)->signOutEverywhere($user);

                        return match (true) {
                            $deleted === null => __('Signed out everywhere.'),
                            $deleted === 1 => __('Signed out everywhere (1 session ended).'),
                            default => __('Signed out everywhere (:count sessions ended).', ['count' => $deleted]),
                        };
                    }),
                Action::make('invite')->label('Email a password link')
                    ->confirm('Email this user a link to choose a new password? Their current password keeps working until they do.')
                    ->visible(fn (Model $user) => ! static::isCurrentUser($user) && ! app(AccountGuard::class)->isLocked($user))
                    ->handle(function (Model $user): string {
                        $actor = auth(app(Panel::class)->getGuard())->user();
                        app(InviteUser::class)->handle($user, $actor instanceof Model ? $actor : null);

                        $said = __('A password link is on its way to :name.', ['name' => static::title($user)]);

                        return is_string($said) ? $said : '';
                    }),
                Action::make('revoke-tokens')->label('Revoke AI tokens')
                    ->confirm(self::revokeQuestion())
                    ->handle(function (Model $user): string {
                        static::refuseWhileImpersonating($user);
                        $count = app(RevokeAiTokens::class)->all($user);

                        return match ($count) {
                            0 => __('This user had no AI access tokens.'),
                            1 => __('1 AI access token revoked.'),
                            default => __(':count AI access tokens revoked.', ['count' => $count]),
                        };
                    }),
                Action::make('lock')->label('Lock account')->destructive()
                    ->confirm('Lock this account? They are signed out everywhere and can\'t log in until someone unlocks it. Nothing is deleted.')
                    ->form(TextInput::make('reason')->label('Reason (optional)')->maxLength(250)->placeholder('e.g. Password may have leaked'))
                    ->visible(fn (Model $user) => ! app(AccountGuard::class)->isLocked($user) && ! static::isCurrentUser($user))
                    ->handle(function (Model $user, array $input): string {
                        if (static::isCurrentUser($user)) {
                            throw new ActionFailed(__('You can\'t lock your own account.'));
                        }
                        app(AccountGuard::class)->lock($user, is_string($input['reason'] ?? null) ? $input['reason'] : null);

                        return __('Account locked.');
                    }),
                Action::make('unlock')->label('Unlock account')
                    ->visible(fn (Model $user) => app(AccountGuard::class)->isLocked($user))
                    ->handle(function (Model $user): string {
                        app(AccountGuard::class)->unlock($user);

                        return __('Account unlocked.');
                    }),
                static::deleteAction(),
                static::bulkDeleteAction(),
            ])
            ->defaultSort('name');
    }

    /**
     * The Security card: lock state, wrong-password lock, sign-outs, AI
     * tokens, the last login, what they own and the latest security
     * events. Four queries, and one per kind of content users own.
     */
    public static function aside(Model $record, Authorizable $user): array
    {
        $id = (string) (is_scalar($record->getKey()) ? $record->getKey() : '');
        $state = app(AccountGuard::class)->state($record);
        $email = $record->getAttribute('email');
        $passwordLock = is_string($email) ? app(LoginThrottle::class)->accountLockedFor($email) : 0;
        $events = Activity::query()->where('source', 'security')->where('subject_type', 'account')->where('subject_id', $id)
            ->where('action', '!=', 'alert sent')
            ->orderByDesc('id')->limit(8)->get();
        $lastLogin = Activity::query()->where('source', 'security')->where('subject_type', 'account')->where('subject_id', $id)
            ->where('action', 'logged in')->orderByDesc('id')->first();

        $card = Card::make('Security')->description('If this account may be in the wrong hands: sign it out everywhere, revoke its AI tokens or lock it from the users list.');
        if ($state?->locked_at !== null) {
            $card->notice(
                $state->locked_by === null
                    ? __('Locked :date', ['date' => self::when($state->locked_at)])
                    : __('Locked :date by :name', ['date' => self::when($state->locked_at), 'name' => $state->locked_by]),
                Card::DANGER,
                trim(($state->locked_reason === null ? '' : $state->locked_reason.' · ').__('This account can\'t log in, open the panel or use its AI tokens until it\'s unlocked.')),
            );
        } elseif ($passwordLock > 0) {
            $minutes = (int) ceil($passwordLock / 60);
            $card->notice('Locked after too many wrong passwords', Card::WARNING, $minutes === 1
                ? __('It unlocks by itself in 1 minute.')
                : __('It unlocks by itself in :count minutes.', ['count' => $minutes]));
        }

        $card->rows([
            // A date the panel shows in its language (as the other dates on the page), and where from on its own line.
            'Last login' => $lastLogin === null ? Say::it('No login recorded') : $lastLogin->created_at,
            'Last login IP' => $lastLogin?->ip_address,
            'AI access tokens' => self::aiTokens($id),
            'Signed out everywhere' => $state?->signed_out_at,
            // What deleting them would deal with (one count query per kind registered).
            ...(app(DeleteUser::class)->labels() === [] ? [] : ['Owns' => self::owned(app(DeleteUser::class)->counts($record)) ?: Say::it('Nothing')]),
        ]);
        $card->list('Latest security events', $events->map(fn (Activity $event) => [
            'label' => Str::ucfirst(Activity::verb($event->action)),
            'meta' => implode(' · ', array_filter([
                $event->note(),
                ($panel = $event->panelId()) === null ? null : Panels::called($panel),
                $event->user_id !== null && $event->user_id !== $id && $event->user_name !== null ? __('by :name', ['name' => $event->user_name]) : null,
                $event->ip_address === null ? null : 'IP '.$event->ip_address,
            ], fn (mixed $part): bool => is_string($part) && $part !== '')) ?: null,
            'at' => $event->created_at,
        ]));
        // The list's row actions, which check the right to update this user again.
        $actions = '/'.trim(route('sunrice.admin.users.index', [], false), '/')."/{$id}/actions";
        if (app(Impersonation::class)->mayStart($user, $record)) {
            $card->button('Impersonate', "{$actions}/impersonate", self::IMPERSONATE);
        }
        $card->button('Sign out everywhere', "{$actions}/sign-out", 'End all of this user\'s sessions? They can log in again with their password.');
        $card->button('Revoke AI tokens', "{$actions}/revoke-tokens", self::revokeQuestion());
        if ($user->can('sunrice.activity.view')) {
            $card->link('See all in the activity log', route('sunrice.admin.activity.index', ['type' => 'account', 'subject' => $id], false));
        }

        return [$card];
    }

    /** What Impersonate asks first. */
    private const IMPERSONATE = 'Use the panel as this user? You can do exactly what they can, until you return to your own account. The activity log keeps both names.';

    /**
     * Impersonate: the panel as this user (StartImpersonation, which checks
     * everything itself). A person in the panel only: AI agents have no session.
     */
    protected static function impersonateAction(): Action
    {
        return Action::make('impersonate')->label('Impersonate')->ability('view')
            ->confirm(self::IMPERSONATE)
            ->authorize(fn (Authorizable $actor, Model $user): bool => app(Impersonation::class)->mayStart($actor, $user))
            ->handle(function (Model $user): never {
                app(StartImpersonation::class)->handle($user);

                // The session is the other user's now: on to their dashboard as a whole new page (their language, their
                // menus), not back to a list they may not see, nor a log line of theirs about it.
                throw new HttpResponseException(Inertia::location(route('sunrice.admin.dashboard')));
            });
    }

    /** Ending someone's sign-ins isn't for whoever is impersonating them. */
    protected static function refuseWhileImpersonating(Model $user): void
    {
        if (app(Impersonation::class)->involves($user)) {
            app(Impersonation::class)->refuseCredentialChange();
        }
    }

    /**
     * The row's (and the edit page's) Delete: it replaces the built-in one
     * to ask what happens to what the user owns.
     */
    protected static function deleteAction(): Action
    {
        $owned = app(DeleteUser::class)->labels();

        return Action::make('delete')->label('Delete…')->ability('delete')->destructive()
            ->confirm($owned === [] ? 'Delete this user? This can\'t be undone.'
                : __('Delete this user? This can\'t be undone. Choose what happens to their :content.', ['content' => self::list(array_map(Say::it(...), $owned))]))
            ->form(...static::deleteFields())
            // On the edit page: what they own.
            ->confirmFor(fn (Model $user): ?string => static::ownsSentence($user))
            ->handle(function (Model $user, array $input): string {
                [$mode, $heir] = static::deleteChoice($input, [$user]);
                $counts = app(DeleteUser::class)->handle($user, $mode, $heir);

                return static::deletedMessage(static::title($user), $counts, $mode, $heir);
            });
    }

    /** Bulk Delete: the same question, for every selected user. */
    protected static function bulkDeleteAction(): Action
    {
        $owned = app(DeleteUser::class)->labels();

        return Action::bulk('delete')->label('Delete…')->ability('delete')->destructive()
            ->confirm($owned === [] ? 'Delete the selected users? This can\'t be undone.'
                : __('Delete the selected users? This can\'t be undone. Choose what happens to their :content.', ['content' => self::list(array_map(Say::it(...), $owned))]))
            ->form(...static::deleteFields())
            ->handle(function (SupportCollection $users, array $input): string {
                [$mode, $heir] = static::deleteChoice($input, array_values($users->all()));
                $counts = [];
                DB::transaction(function () use ($users, $mode, $heir, &$counts): void {
                    foreach ($users as $user) {
                        foreach (app(DeleteUser::class)->handle($user, $mode, $heir) as $label => $count) {
                            $counts[$label] = ($counts[$label] ?? 0) + $count;
                        }
                    }
                });
                $title = $users->count() === 1 ? __('1 user') : __(':count users', ['count' => $users->count()]);

                return static::deletedMessage(is_string($title) ? $title : '', $counts, $mode, $heir);
            });
    }

    /** @return list<Field> what the Delete dialogs ask */
    protected static function deleteFields(): array
    {
        return [
            Select::make('content')->label('Their content')->required()->default(DeleteUser::KEEP)->options([
                DeleteUser::REASSIGN => 'Transfer to another user',
                DeleteUser::KEEP => 'Keep it, without an owner',
                DeleteUser::DELETE => 'Delete it (entries and comments go to the trash; uploads stay)',
            ]),
            Select::make('heir')->label('Transfer to')->verbatim()->options(static fn (): array => static::heirs())->withoutTargets()
                ->help('Only when giving their content to another user.'),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<Model>  $deleting  the users being deleted: none of them can be the heir
     * @return array{string, ?Model} the mode and, when reassigning, the heir
     *
     * @throws ValidationException under "heir", so the dialog stays open with the choices made
     */
    protected static function deleteChoice(array $input, array $deleting = []): array
    {
        $heir = isset($input['heir']) && is_scalar($input['heir']) ? static::model()::query()->find($input['heir']) : null;
        $heir = $heir instanceof Model ? $heir : null;
        $mode = is_string($input['content'] ?? null) ? $input['content'] : DeleteUser::KEEP;
        if ($mode === DeleteUser::REASSIGN && ($heir === null || array_filter($deleting, fn (Model $user): bool => $user->is($heir)) !== [])) {
            throw ValidationException::withMessages(['heir' => __('Choose another user to give their content to.')]);
        }

        return [$mode, $heir];
    }

    /** "They own 3 entries and 1 upload.", or null when they own nothing. */
    protected static function ownsSentence(Model $user): ?string
    {
        $owned = self::owned(app(DeleteUser::class)->counts($user));
        $said = $owned === '' ? null : __('They own :content.', ['content' => $owned]);

        return is_string($said) ? $said : null;
    }

    /**
     * "Rina deleted. Their 3 entries went to Dewi.", in the panel's language.
     *
     * @param  array<string, int>  $counts
     */
    protected static function deletedMessage(string $title, array $counts, string $mode, ?Model $heir): string
    {
        $what = self::owned($counts);
        $replace = ['title' => $title, 'content' => $what, 'heir' => $heir instanceof Model ? static::title($heir) : ''];
        $message = match (true) {
            $what === '' => __(':title deleted.', $replace),
            $mode === DeleteUser::REASSIGN => __(':title deleted. Their :content went to :heir.', $replace),
            $mode === DeleteUser::DELETE && isset($counts['uploads']) => __(':title deleted. Their :content got deleted, apart from uploads, which stay without an uploader.', $replace),
            $mode === DeleteUser::DELETE => __(':title deleted. Their :content got deleted.', $replace),
            default => __(':title deleted. Their :content have no owner now.', $replace),
        };

        return is_string($message) ? $message : $title;
    }

    /** A new user starts with an unguessable password, so one created with an invitation has one. */
    public static function newRecord(): Model
    {
        $user = parent::newRecord();
        $user->setAttribute('password', Hash::make(Str::random(40)));

        return $user;
    }

    public static function deleteRecord(Model $record): void
    {
        app(DeleteUser::class)->handle($record, DeleteUser::KEEP);
    }

    /**
     * Who may receive a deleted user's content: the users who may open the
     * panel, by name. Asked once per request, for the row's and the bulk Delete.
     *
     * @return array<string, string> id => name
     */
    protected static function heirs(): array
    {
        self::$heirs ??= new WeakMap;

        return self::$heirs[request()] ??= self::findHeirs();
    }

    /** @return array<string, string> id => name */
    private static function findHeirs(): array
    {
        $query = static::model()::query();
        $access = fn (Builder $permissions) => $permissions->where('name', Panel::ACCESS);
        $users = $query->select([$query->getModel()->getKeyName(), 'name', 'email'])
            ->where(fn (Builder $user) => $user->whereHas('permissions', $access)
                ->orWhereHas('roles', fn (Builder $role) => $role->where('name', SyncPermissions::superAdminRole())->orWhereHas('permissions', $access)))
            ->orderBy('name')->get();
        $heirs = [];
        foreach ($users as $user) {
            $key = $user->getKey();
            if (is_scalar($key)) {
                $heirs[(string) $key] = static::title($user);
            }
        }

        return $heirs;
    }

    protected static function isCurrentUser(Model $user): bool
    {
        $current = auth(app(Panel::class)->getGuard())->user();

        return $current instanceof Model && $user->is($current);
    }

    public static function validateRecord(Model $record, array $input, string $operation): void
    {
        $impersonated = app(Impersonation::class)->involves($record);
        if ($operation !== 'edit' || (! $impersonated && ! static::isCurrentUser($record))) {
            return;
        }
        $email = $record->getAttribute('email');
        $changesEmail = is_string($input['email'] ?? null) && $input['email'] !== $email;
        $changesPassword = is_string($input['password'] ?? null) && $input['password'] !== '';
        if (! $changesEmail && ! $changesPassword) {
            return;
        }
        if ($impersonated) {
            app(Impersonation::class)->refuseCredentialField($changesEmail ? 'email' : 'password');
        }
        Validator::make($input, [
            'current_password' => ['required', 'string', 'current_password:'.app(Panel::class)->getGuard()],
        ], [
            'current_password.required' => __('Type your current password to change your email address or password.'),
            'current_password.current_password' => __('That isn\'t your current password.'),
        ])->validate();
    }

    public static function can(Authorizable $user, string $ability, ?Model $record = null): bool
    {
        if ($record === null || ! $user instanceof Model) {
            return true;
        }
        if ($record->is($user)) {
            // Their own account: name, email and password, never delete.
            return $ability !== 'delete';
        }

        return app(PermissionRank::class)->canManageUser($user, $record);
    }

    /** The roles checkboxes: the roles the signed-in user may give out. */
    protected static function rolesField(): CheckboxList
    {
        return CheckboxList::make('roles')
            ->options(function (): array {
                $actor = auth(app(Panel::class)->getGuard())->user();
                $rank = app(PermissionRank::class);

                return static::roles()
                    ->filter(fn (Model $role) => $actor instanceof Model && $rank->canManageRole($actor, $role))
                    ->mapWithKeys(fn (Model $role) => [static::name($role) => RoleResource::displayName(static::name($role))])
                    ->all();
            })
            ->loadUsing(fn (Model $user) => array_map(static::name(...), [...static::rolesOf($user)]))
            ->saveUsing(function (Model $user, mixed $chosen): void {
                // Roles that aren't offered (another guard's, or ones out of
                // the editor's reach) stay as they are.
                $offered = static::rolesField()->values();
                $chosen = is_array($chosen) ? $chosen : [];
                $keep = static::rolesOf($user)->filter(fn (Model $role) => ! in_array(static::name($role), $offered, true));
                $roles = static::roles()->filter(fn (Model $role) => in_array(static::name($role), $chosen, true))->merge($keep);

                // Together with what the user has directly, the roles must leave them strictly below the editor.
                $actor = auth(app(Panel::class)->getGuard())->user();
                if ($actor instanceof Model) {
                    $permissions = static::namesOf($user->getRelationValue('permissions'));
                    foreach ($roles as $role) {
                        $permissions = [...$permissions, ...static::namesOf($role->getRelationValue('permissions'))];
                    }
                    if (! app(PermissionRank::class)->isStrictlyBelow($actor, array_values(array_unique($permissions)))) {
                        throw ValidationException::withMessages(['roles' => __('Together these roles would give as much access as yours or more. Ask someone with more access.')]);
                    }
                }

                $before = array_map(static::name(...), [...static::rolesOf($user)]);
                $user->syncRoles($roles->all()); // @phpstan-ignore method.notFound (model() checks the user model uses HasRoles)
                $after = array_map(static::name(...), [...$roles]);
                static::recordChange('roles changed', $user, $before, $after);
            })
            ->disabled(function (?Model $user): bool {
                $current = auth(app(Panel::class)->getGuard())->user();

                return $user !== null && $current instanceof Model && $user->is($current);
            })
            ->help('You can give roles with less access than your own. Nobody can change their own roles.');
    }

    /**
     * A security event when what someone may do changed, with `added` and
     * `removed` lists in its properties and a note: "added: editor; removed: author".
     *
     * @param  list<string>  $before
     * @param  list<string>  $after
     */
    protected static function recordChange(string $action, Model $subject, array $before, array $after): void
    {
        $added = array_values(array_diff($after, $before));
        $removed = array_values(array_diff($before, $after));
        if ($added === [] && $removed === []) {
            return;
        }
        $note = implode('; ', array_filter([
            $added === [] ? null : 'added: '.implode(', ', $added),
            $removed === [] ? null : 'removed: '.implode(', ', $removed),
        ]));
        app(SecurityLog::class)->record($action, $subject, null, ['note' => $note, 'added' => $added, 'removed' => $removed]);
    }

    /**
     * The roles of the panel's guard, with their permissions.
     *
     * @return Collection<int, Model>
     */
    protected static function roles(): Collection
    {
        return RoleResource::model()::query()->where('guard_name', app(Panel::class)->getGuard())->with('permissions')->orderBy('name')->get();
    }

    /** @return Collection<int, Model> */
    protected static function rolesOf(Model $user): Collection
    {
        $roles = $user->getRelationValue('roles');

        return $roles instanceof Collection ? $roles : new Collection;
    }

    protected static function name(Model $role): string
    {
        $name = $role->getAttribute('name');

        return is_string($name) ? $name : '';
    }

    /** @return list<string> the names of a collection of roles or permissions */
    protected static function namesOf(mixed $models): array
    {
        if (! $models instanceof Collection) {
            return [];
        }

        return array_values(array_filter($models->map(fn (Model $m) => $m->getAttribute('name'))->all(), 'is_string'));
    }

    /** A date and time in the panel's language: "Oct 23, 2026 7:06 AM", "23 Okt 2026 07.06". */
    private static function when(CarbonInterface $at): string
    {
        return $at->locale(app()->getLocale())->isoFormat('lll');
    }

    /**
     * "2 uploads and 1 entry".
     *
     * @param  array<string, int>  $counts  label => count
     */
    private static function owned(array $counts): string
    {
        return self::list(array_map(fn (int $count, string $label) => $count.' '.Say::it($count === 1 ? Str::singular($label) : $label), $counts, array_keys($counts)));
    }

    /** How many AI access tokens they have, and in which panel when there are several: "Admin panel: 1, Customer panel: 2". */
    private static function aiTokens(string $id): int|string
    {
        $tokens = AiToken::query()->where('user_id', $id);
        if (count(Panels::all()) === 1) {
            return $tokens->count();
        }

        return $tokens->get()->countBy('panel')->sortKeys()->map(fn (int $count, string $panel): string => Panels::called($panel).": {$count}")->implode(', ') ?: 0;
    }

    private static function revokeQuestion(): string
    {
        return count(Panels::all()) === 1
            ? 'Revoke all of this user\'s AI access tokens? AI agents using them stop working at once.'
            : 'Revoke all of this user\'s AI access tokens, in every panel? AI agents using them stop working at once.';
    }

    /**
     * "a, b and c".
     *
     * @param  list<string>  $items
     */
    private static function list(array $items): string
    {
        $last = array_pop($items);

        return $last === null ? '' : ($items === [] ? $last : __(':items and :last', ['items' => implode(', ', $items), 'last' => $last]));
    }
}
