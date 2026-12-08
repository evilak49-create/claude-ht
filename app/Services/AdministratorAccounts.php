<?php

namespace App\Services;

use App\Models\Administrator;
use App\Support\AdminAccess;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

class AdministratorAccounts
{
    public function create(Administrator $actor, array $data): string
    {
        abort_unless($actor->allows('system.manage'), 403);
        $password = Str::password(24, symbols: false);
        Administrator::create([
            ...$this->attributes($data),
            'password' => $password,
            'enabled' => true,
            'must_change_password' => true,
            'requires_totp' => true,
        ]);

        return $password;
    }

    public function edit(Administrator $actor, Administrator $account, array $data): void
    {
        $this->change($actor, $account, $this->attributes($data));
    }

    public function changePassword(Administrator $actor, Administrator $account, #[SensitiveParameter] string $password): void
    {
        abort_unless($actor->allows('system.manage'), 403);
        Validator::make(['password' => $password], ['password' => self::passwordRules()])->validate();

        $this->change($actor, $account, ['password' => Hash::make($password), 'must_change_password' => false]);
    }

    public static function passwordRules(): array
    {
        return ['bail', 'required', 'string', Password::min(12), function (string $attribute, string $value, Closure $fail): void {
            if (strlen($value) > 72 || str_contains($value, "\0")) {
                $fail('密码最多允许 72 字节，且不能包含空字符。');
            }
        }];
    }

    public function resetTotp(Administrator $actor, Administrator $account): void
    {
        $this->change($actor, $account, ['requires_totp' => true, 'totp_secret' => null, 'totp_last_step' => null], true);
    }

    public function setEnabled(Administrator $actor, Administrator $account, bool $enabled): void
    {
        $this->change($actor, $account, ['enabled' => $enabled]);
    }

    private function change(Administrator $actor, Administrator $account, array $attributes, bool $revoke = false): void
    {
        abort_unless($actor->allows('system.manage'), 403);

        $account->getConnection()->transaction(function () use ($actor, $account, $attributes, $revoke): void {
            // Lock the enabled administrator set in a consistent order before editing one account.
            $administrators = Administrator::query()->where('role', AdminAccess::ADMINISTRATOR)->where('enabled', true)
                ->orderBy('id')->lockForUpdate()->get();
            $locked = Administrator::query()->lockForUpdate()->findOrFail($account->id);
            $keepsAdminAccess = ($attributes['role'] ?? $locked->role) === AdminAccess::ADMINISTRATOR
                && ($attributes['enabled'] ?? $locked->enabled);
            if (! $keepsAdminAccess && $administrators->contains('id', $locked->id) && $administrators->count() === 1) {
                throw ValidationException::withMessages(['account' => '请保留至少一个启用的系统管理员账号。']);
            }

            $locked->forceFill($attributes);
            if ($revoke || $locked->isDirty(['username', 'email', 'role', 'enabled', 'password', 'requires_totp', 'totp_secret', 'ip_allowlist'])) {
                if ($locked->is($actor) && $locked->isDirty('ip_allowlist') && ! $locked->canSignInFrom(request()->ip())) {
                    throw ValidationException::withMessages(['account' => '自己的白名单必须包含当前登录 IP。']);
                }
                $locked->session_version++;
                $locked->remember_token = null;
            }
            $locked->save();
        }, 3);
    }

    private function attributes(array $data): array
    {
        $data = Arr::only($data, ['name', 'email', 'username', 'role', 'ip_allowlist']);
        $data['email'] = filled($data['email'] ?? null) ? mb_strtolower(trim($data['email'])) : null;
        $data['username'] = mb_strtolower(trim($data['username']));
        $data['ip_allowlist'] = self::parseAllowlist($data['ip_allowlist'] ?? null);

        return $data;
    }

    public static function parseAllowlist(?string $text): array
    {
        $addresses = preg_split('/[\s,，]+/u', trim($text ?? ''), flags: PREG_SPLIT_NO_EMPTY);
        foreach ($addresses as $entry) {
            $parts = explode('/', $entry);
            $ip = $parts[0];
            $prefix = $parts[1] ?? null;
            $size = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? 128 : 32;
            if (count($parts) > 2 || ! filter_var($ip, FILTER_VALIDATE_IP)
                || ($prefix !== null && (! ctype_digit($prefix) || (int) $prefix > $size))) {
                throw ValidationException::withMessages(['ip_allowlist' => '请输入有效的 IP 地址或 CIDR 网段。']);
            }
        }

        return array_values(array_unique($addresses));
    }
}
