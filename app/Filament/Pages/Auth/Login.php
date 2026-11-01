<?php

namespace App\Filament\Pages\Auth;

use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/** Admin login with a plain account name (no e-mail address needed). */
class Login extends BaseLogin
{
    protected function getEmailFormComponent(): Component
    {
        return TextInput::make('username')->label('账号')->required()->autocomplete('username')->autofocus()->maxLength(60);
    }

    protected function getCredentialsFromFormData(#[SensitiveParameter] array $data): array
    {
        return ['username' => $data['username'], 'password' => $data['password']];
    }

    protected function throwFailureValidationException(): never
    {
        throw ValidationException::withMessages(['data.username' => __('filament-panels::auth/pages/login.messages.failed')]);
    }
}
