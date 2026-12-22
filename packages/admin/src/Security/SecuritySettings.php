<?php

declare(strict_types=1);

namespace Sunrice\Admin\Security;

use Spatie\Permission\Models\Role;
use Sunrice\Admin\Actions\Permissions\SyncPermissions;
use Sunrice\Admin\Auth\PasswordPolicy;
use Sunrice\Admin\Panel;
use Sunrice\Admin\Resources\Forms\CheckboxList;
use Sunrice\Admin\Resources\Forms\Form;
use Sunrice\Admin\Resources\Forms\ListInput;
use Sunrice\Admin\Resources\Forms\Section;
use Sunrice\Admin\Resources\Forms\Toggle;
use Sunrice\Admin\Settings\MailSettings;
use Sunrice\Admin\Settings\Settings;
use Sunrice\Admin\Users\RoleResource;

/**
 * Settings → Security, guarded by sunrice.settings.security. Part of
 * every panel.
 *
 * @api
 */
final class SecuritySettings extends Settings
{
    /** After the password, ask for a code sent by email (see TwoFactorLogin). */
    public bool $twoFactor = false;

    /** Every password the panel sets follows the strong rules (PasswordPolicy), unless the config forces it. */
    public bool $strongPasswords = true;

    /** With strong passwords: someone who signs in with a password that fails them is asked to choose another. */
    public bool $changeWeakPasswords = true;

    /** People with the permission (super admins have it) may use the panel as someone else (Impersonation). Off: nobody, and sessions doing it end. */
    public bool $impersonation = true;

    /** @var list<string> roles whose people get security alerts, besides super admins and config's */
    public array $alertRoles = [];

    /** More addresses for security alerts, one per line. */
    public string $alertEmails = '';

    public static function key(): string
    {
        return 'security';
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Section::make('Signing in')->schema([
                Toggle::make('twoFactor')->label('Two-factor login')
                    ->rules([function (string $attribute, mixed $value, \Closure $fail): void {
                        // Turning it on while mail only goes to the log would lock everyone out.
                        if (filter_var($value, FILTER_VALIDATE_BOOLEAN) && ! app(self::class)->twoFactor && ! MailSettings::info()['delivers']) {
                            $fail(__('The app can\'t send email yet (the :mailer mailer only writes to the log), so nobody would get their login code. Set up mail first: see Settings → Mail.', ['mailer' => MailSettings::info()['transport']]));
                        }
                    }])
                    ->help('Everyone also enters a 6-digit code sent by email. Check that email works first (Settings → Mail → Send a test email), or nobody can sign in.')
                    ->developerHelp('Locked out because email stopped working? Turn it off on the server: `php artisan sunrice:two-factor off`'),
            ]),
            Section::make('Passwords')->schema([
                Toggle::make('strongPasswords')->label('Require strong passwords')
                    ->disabled(fn (): bool => is_bool(config('sunrice-admin.auth.strong_passwords')))
                    ->help(__('New passwords need :min characters or more, upper and lower case letters, a number and a symbol, can\'t be the person\'s email address or name, and mustn\'t have appeared in a known data leak. Off: the app\'s own password rules.', ['min' => PasswordPolicy::minLength()]))
                    ->developerHelp('`sunrice-admin.auth.strong_passwords` (true or false) in config/sunrice-admin.php forces it whatever this says; `auth.password_min` sets the length and `auth.password_uncompromised` the data leak check.'),
                Toggle::make('changeWeakPasswords')->label('Ask people with a weak password to change it when they sign in')
                    ->showWhen('strongPasswords', true)
                    ->help('After signing in, someone whose password doesn\'t meet the rules is asked to choose a stronger one before they can do anything else.'),
            ]),
            Section::make('Impersonation')->schema([
                Toggle::make('impersonation')->label('Allow impersonation')
                    ->help('Super admins, and roles with the "Impersonate users" permission, can use the panel as someone with less access, from the Users screen. Turned off, nobody can, and anyone doing it now returns to their own account.'),
            ]),
            Section::make('Security alerts')->schema([
                CheckboxList::make('alertRoles')->label('Also send alerts to these roles')
                    ->verbatim()->options(fn (): array => self::roles())
                    ->help('Super admins always get them.'),
                ListInput::make('alertEmails')->label('And to these addresses')->emails()->addLabel('Add address')->max(50)->maxLength(2000)
                    ->placeholder('security@example.com'),
            ]),
        ]);
    }

    /** @return array<string, string> the roles to choose from (super admins get alerts anyway) */
    private static function roles(): array
    {
        $roles = [];
        foreach (Role::query()->where('guard_name', app(Panel::class)->getGuard())->orderBy('name')->pluck('name') as $name) {
            if (is_string($name) && $name !== SyncPermissions::superAdminRole()) {
                $roles[$name] = RoleResource::displayName($name);
            }
        }

        return $roles;
    }

    /**
     * The valid addresses in a list typed one per line (or with commas).
     *
     * @return list<string>
     */
    public static function emails(string $list): array
    {
        return array_values(array_filter(preg_split('/[\s,;]+/', $list) ?: [], fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false));
    }
}
