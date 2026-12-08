<?php

namespace App\Models;

use App\Support\AdminAccess;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\IpUtils;

#[Fillable(['name', 'email', 'username', 'password', 'role', 'enabled', 'ip_allowlist', 'must_change_password', 'requires_totp'])]
#[Hidden(['password', 'remember_token', 'totp_secret', 'totp_last_step', 'session_version'])]
class Administrator extends Authenticatable implements FilamentUser, HasAppAuthentication
{
    protected $attributes = [
        'role' => AdminAccess::ADMINISTRATOR,
        'enabled' => true,
        'session_version' => 0,
    ];

    public function canAccessPanel(Panel $panel): bool
    {
        return $panel->getId() === 'admin' && $this->canSignInFrom(request()->ip());
    }

    public function allows(string $ability): bool
    {
        return $this->enabled && ! $this->needsSecuritySetup()
            && ($this->role === AdminAccess::ADMINISTRATOR
                || in_array($ability, AdminAccess::ROLE_ABILITIES[$this->role] ?? [], true));
    }

    public function canSignInFrom(?string $ip): bool
    {
        return $this->enabled && (blank($this->ip_allowlist) || ($ip !== null && IpUtils::checkIp($ip, $this->ip_allowlist)));
    }

    public function needsSecuritySetup(): bool
    {
        return $this->must_change_password || ($this->requires_totp && blank($this->totp_secret));
    }

    public function setLoginPassword(#[SensitiveParameter] string $password): void
    {
        $this->attributes['password'] = Hash::driver('argon2id')->make($password);
    }

    public function verifiesLoginPassword(#[SensitiveParameter] string $password): bool
    {
        return password_verify($password, (string) $this->getAuthPassword());
    }

    public function getAppAuthenticationSecret(): ?string
    {
        return $this->totp_secret;
    }

    public function getAppAuthenticationHolderName(): string
    {
        return $this->username ?? $this->email ?? (string) $this->id;
    }

    public function saveAppAuthenticationSecret(#[SensitiveParameter] ?string $secret): void
    {
        $this->forceFill(['totp_secret' => $secret, 'totp_last_step' => null])->save();
    }

    public function consumeTotp(#[SensitiveParameter] string $code): bool
    {
        if (preg_match('/\A[0-9]{6}\z/', $code) !== 1) {
            return false;
        }

        return $this->getConnection()->transaction(function () use ($code): bool {
            $locked = static::query()->lockForUpdate()->findOrFail($this->getKey());
            if (! $locked->enabled || blank($secret = $locked->getAppAuthenticationSecret())) {
                return false;
            }
            $step = app(Google2FA::class)->verifyKeyNewer($secret, $code, $locked->totp_last_step ?? 0, 1);
            if ($step === false) {
                return false;
            }

            return static::query()->whereKey($locked->getKey())
                ->where('session_version', $locked->session_version)
                ->where(fn ($query) => $query->whereNull('totp_last_step')->orWhere('totp_last_step', '<', $step))
                ->update(['totp_last_step' => $step]) === 1;
        }, 3);
    }

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'enabled' => 'boolean',
            'must_change_password' => 'boolean',
            'requires_totp' => 'boolean',
            'totp_secret' => 'encrypted',
            'totp_last_step' => 'integer',
            'session_version' => 'integer',
            'ip_allowlist' => 'array',
            'last_login_at' => 'datetime',
        ];
    }
}
