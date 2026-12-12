<?php

namespace App\Filament\Pages\Auth;

use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Validation\ValidationException;

class Login extends BaseLogin
{
    public function authenticate(): ?LoginResponse
    {
        try {
            return parent::authenticate();
        } catch (DecryptException) {
            $this->userUndertakingMultiFactorAuthentication = null;

            throw ValidationException::withMessages([
                'data.email' => sprintf(
                    '%s %s %s',
                    'Unable to decrypt two-factor authentication data.',
                    'Contact an administrator to restore the previous application key',
                    'or reset your two-factor authentication.',
                ),
            ]);
        }
    }
}
