<?php

declare(strict_types=1);

namespace Sunrice\Tests\Admin\Fixtures;

use Sunrice\Admin\Resources\Forms\Form;
use Sunrice\Admin\Resources\Forms\NumberInput;
use Sunrice\Admin\Resources\Forms\Secret;
use Sunrice\Admin\Resources\Forms\Section;
use Sunrice\Admin\Resources\Forms\TextInput;
use Sunrice\Admin\Resources\Forms\Toggle;
use Sunrice\Admin\Settings\Encrypted;
use Sunrice\Admin\Settings\Settings;

final class SignInSettings extends Settings
{
    public bool $loginCode = true;

    public int $codeMinutes = 10;

    public string $redirect = 'private.example';

    public string $hidden = 'hiddenvalue';

    public string $gated = 'gatedvalue';

    #[Encrypted]
    public string $secret = 'secretvalue';

    #[Encrypted]
    public string $encrypted = 'encryptedvalue';

    public static function key(): string
    {
        return 'accounts';
    }

    public static function available(): bool
    {
        return config('tests.show-account-settings', true) === true;
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Section::make('Sign-in')->schema([
                Toggle::make('loginCode')->label('Sign in with a code sent by email')->span(2),
                NumberInput::make('codeMinutes')->label('A code works for (minutes)')->showWhen('loginCode'),
                TextInput::make('redirect')->help('Landing page after sign-in')->searchAliases('return URL'),
                TextInput::make('hidden')->visible(false)->searchAliases('hiddenalias'),
                TextInput::make('gated')->visible(fn (): bool => auth()->user()?->can('test.field.view') === true)
                    ->help(fn (): string => 'dynamichelp'),
            ]),
            Section::make('Credentials')->schema([
                Secret::make('secret')->label('Secret credential'),
                TextInput::make('encrypted')->label('Encrypted credential'),
            ]),
        ]);
    }
}
