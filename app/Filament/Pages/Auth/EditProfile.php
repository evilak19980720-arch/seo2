<?php

namespace App\Filament\Pages\Auth;

use Filament\Auth\Pages\EditProfile as BaseEditProfile;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;

/** Profile with the login account name in place of an e-mail address. */
class EditProfile extends BaseEditProfile
{
    protected function getEmailFormComponent(): Component
    {
        return TextInput::make('username')->label('登录账号')->required()->minLength(3)->maxLength(60)
            ->regex('/^[A-Za-z0-9_.-]+$/')->unique(ignoreRecord: true);
    }
}
