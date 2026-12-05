<?php

namespace App\Filament\Pages;

use App\Models\Administrator;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Illuminate\Contracts\Auth\Authenticatable;
use SensitiveParameter;

class AdminLogin extends Login
{
    public function authenticate(): ?LoginResponse
    {
        $response = parent::authenticate();
        $user = Filament::auth()->user();
        if ($response !== null && $user instanceof Administrator) {
            session(['admin.session_version' => $user->session_version]);
            $user->forceFill(['last_login_at' => now(), 'last_login_ip' => request()->ip()])->save();
        }

        return $response;
    }

    protected function getMultiFactorChallengePasswordKey(Authenticatable $user): string
    {
        return hash('sha256', parent::getMultiFactorChallengePasswordKey($user).':'.($user instanceof Administrator ? $user->session_version : ''));
    }

    protected function getEmailFormComponent(): Component
    {
        return TextInput::make('email')
            ->label('账号或邮箱')
            ->required()
            ->maxLength(255)
            ->autocomplete('username')
            ->autofocus();
    }

    protected function getRememberFormComponent(): Component
    {
        return parent::getRememberFormComponent()->hidden()->dehydrated(false);
    }

    protected function getCredentialsFromFormData(#[SensitiveParameter] array $data): array
    {
        $identity = trim($data['email']);
        $field = str_contains($identity, '@') ? 'email' : 'username';

        return [
            $field => $identity,
            'password' => $data['password'],
        ];
    }
}
