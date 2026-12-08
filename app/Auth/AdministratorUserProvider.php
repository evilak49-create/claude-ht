<?php

namespace App\Auth;

use App\Models\Administrator;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Hash;
use SensitiveParameter;

class AdministratorUserProvider extends EloquentUserProvider
{
    public function validateCredentials(Authenticatable $user, #[SensitiveParameter] array $credentials): bool
    {
        return $user instanceof Administrator && is_string($credentials['password'] ?? null)
            && $user->verifiesLoginPassword($credentials['password']);
    }

    public function rehashPasswordIfRequired(Authenticatable $user, #[SensitiveParameter] array $credentials, bool $force = false): void
    {
        if (! $user instanceof Administrator || password_get_info($user->getAuthPassword())['algoName'] !== 'argon2id') {
            parent::rehashPasswordIfRequired($user, $credentials, $force);

            return;
        }

        if ($force || Hash::driver('argon2id')->needsRehash($user->getAuthPassword())) {
            $user->setLoginPassword($credentials['password']);
            $user->save();
        }
    }
}
