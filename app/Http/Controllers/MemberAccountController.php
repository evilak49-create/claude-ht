<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Promotions;
use App\Services\RegistrationCaptcha;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use App\Services\PublicAssets;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use MaxMind\Db\Reader;
use Throwable;

class MemberAccountController extends Controller
{
    private const PHONE_RULE = 'regex:/^\+[1-9][0-9]{6,14}$/D';

    private const AVATAR_DIRECTORY = 'member-avatars';

    private const AVATAR_FILE_RULES = ['image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:max_width=2048,max_height=2048'];

    private const AVATAR_PRESET_COUNTRIES = [
        'AE', 'AU', 'BD', 'BR', 'CA', 'CN', 'DE', 'ES', 'FR', 'GB', 'HK', 'ID', 'IN',
        'JP', 'KR', 'MO', 'MY', 'PH', 'PK', 'PT', 'SG', 'TH', 'TW', 'US', 'VN',
    ];

    public function registrationRegion(Request $request): JsonResponse
    {
        $ip = $request->ip();
        $database = resource_path('geo/user-country.mmdb');
        $country = null;
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false && is_readable($database)) {
            $reader = new Reader($database);
            try {
                $record = $reader->get($ip);
                $country = $record['country']['iso_code'] ?? null;
            } finally {
                $reader->close();
            }
        }

        return response()->json(['data' => ['country' => $country]])->header('Cache-Control', 'no-store');
    }

    public function registrationCaptcha(RegistrationCaptcha $captcha): JsonResponse
    {
        return response()->json(['data' => $captcha->issue()])->header('Cache-Control', 'no-store');
    }

    public function register(Request $request, RegistrationCaptcha $captcha): JsonResponse
    {
        $this->normalizePhone($request);
        $data = $request->validate([
            'phone' => ['required', self::PHONE_RULE, Rule::unique('users', 'phone')],
            'name' => ['nullable', 'string', 'max:80'],
            'password' => ['required', 'string', 'min:8', 'confirmed', $this->validatePasswordBytes(...)],
            'invite_code' => ['nullable', 'string', 'max:24', Rule::exists('users', 'invite_code')],
            'phone_country' => ['nullable', 'string', 'regex:/^[A-Z]{2}$/D'],
            'avatar_country' => ['nullable', 'string', 'regex:/^[A-Z]{2}$/D'],
            'avatar_preset' => ['nullable', 'required_with:avatar_preset_country', 'integer', $this->avatarPresetRange($request), 'prohibits:avatar'],
            'avatar_preset_country' => ['nullable', 'string', Rule::in(self::AVATAR_PRESET_COUNTRIES)],
            'avatar' => ['nullable', ...self::AVATAR_FILE_RULES],
            'telegram' => ['nullable', 'string', 'regex:/^@?[A-Za-z0-9_]{1,32}$/D'],
            'whatsapp' => ['nullable', 'string', self::PHONE_RULE],
            'promotion_visitor' => ['nullable', 'uuid'],
            'captcha_id' => ['required', 'uuid'],
            'captcha_answer' => ['required', 'string', 'regex:/^[A-Za-z0-9]{5}$/D'],
        ]);
        $captcha->consume($data['captcha_id'], $data['captcha_answer']);
        $avatar = isset($data['avatar']) ? $this->storeAvatar($data['avatar']) : null;

        try {
            return DB::transaction(function () use ($data, $request, $avatar): JsonResponse {
                $inviter = isset($data['invite_code'])
                    ? User::query()->where('invite_code', $data['invite_code'])->lockForUpdate()->firstOrFail()
                    : null;
                $member = User::query()->create([
                    'phone' => $data['phone'],
                    'phone_country' => $data['phone_country'] ?? null,
                    'telegram' => isset($data['telegram']) ? ltrim($data['telegram'], '@') : null,
                    'whatsapp' => $data['whatsapp'] ?? null,
                    'name' => $data['name'] ?? $data['phone'],
                    'password' => $data['password'],
                    'invite_code' => strtoupper(Str::random(16)),
                    'inviter_id' => $inviter?->id,
                ]);

                $attribution = app(\App\Services\ChannelAttribution::class)->attribution($data['promotion_visitor'] ?? null);
                $member->forceFill(['registration_ip' => $request->ip(), 'registration_country' => $data['phone_country'] ?? null,
                    'avatar_path' => $avatar, 'avatar_preset' => $data['avatar_preset'] ?? null, 'avatar_country' => $data['avatar_country'] ?? null,
                    'avatar_preset_country' => $data['avatar_preset_country'] ?? null,
                    'promotion_channel_id' => $attribution['channel'],
                    'promotion_tracking_context' => $attribution['context'],
                ])->save();
                app(\App\Services\PromotionTracking::class)->member($member, 'registration_complete');
                if ($inviter) {
                    app(Promotions::class)->registered($member);
                }

                return $this->session($member->refresh(), 201);
            }, 3);
        } catch (Throwable $exception) {
            if ($avatar !== null) {
                $this->deleteAvatar($avatar);
            }
            if ($exception instanceof UniqueConstraintViolationException && User::query()->where('phone', $data['phone'])->exists()) {
                throw ValidationException::withMessages(['phone' => '此手机号已注册。']);
            }
            throw $exception;
        }
    }

    public function login(Request $request): JsonResponse
    {
        $this->normalizePhone($request);
        $data = $request->validate([
            'phone' => ['required', self::PHONE_RULE],
            'password' => ['required', 'string', $this->validatePasswordBytes(...)],
        ]);

        return DB::transaction(function () use ($data): JsonResponse {
            $member = User::query()->where('phone', $data['phone'])->lockForUpdate()->first();
            $valid = Hash::check($data['password'], $member?->password ?? '$2y$12$zDBBoRA0h84EXX5hu41QJOViCSlWZ1bRzqO4Jh9nOd6z/1M69rFmK');
            if (! $member || ! $valid || $member->disabled_at || $member->temporary_password_expires_at?->isPast()) {
                throw ValidationException::withMessages(['phone' => '手机号码或密码有误。']);
            }

            return $this->session($member);
        }, 3);
    }

    public function profile(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->member($request->user())]);
    }

    public function uploadAvatar(Request $request): JsonResponse
    {
        $data = $request->validate([
            'avatar' => ['required_without:avatar_preset', ...self::AVATAR_FILE_RULES],
            'avatar_preset' => ['required_without:avatar', 'required_with:avatar_preset_country', 'integer', $this->avatarPresetRange($request), 'prohibits:avatar'],
            'avatar_preset_country' => ['nullable', 'string', Rule::in(self::AVATAR_PRESET_COUNTRIES)],
        ]);

        return $this->replaceAvatar($request->user(), isset($data['avatar']) ? $this->storeAvatar($data['avatar']) : null,
            isset($data['avatar_preset']) ? (int) $data['avatar_preset'] : null, $data['avatar_preset_country'] ?? null);
    }

    private function avatarPresetRange(Request $request): string
    {
        return $request->filled('avatar_preset_country') ? 'between:1,2' : 'between:1,16';
    }

    private function storeAvatar(UploadedFile $file): string
    {
        $url = app(PublicAssets::class)->store($file, self::AVATAR_DIRECTORY);

        return str_starts_with($url, '/storage/') ? substr($url, 9) : $url;
    }

    public function resetAvatar(Request $request): JsonResponse
    {
        return $this->replaceAvatar($request->user(), null);
    }

    private function replaceAvatar(User $user, ?string $path, ?int $preset = null, ?string $presetCountry = null): JsonResponse
    {
        try {
            $previous = DB::transaction(function () use ($user, $path, $preset, $presetCountry): ?string {
                $member = User::query()->lockForUpdate()->findOrFail($user->getKey());
                $previous = $member->avatar_path;
                $member->avatar_path = $path;
                $member->avatar_preset = $preset;
                $member->avatar_preset_country = $presetCountry;
                $member->save();

                return $previous;
            }, 3);
        } catch (Throwable $error) {
            if ($path !== null) {
                $this->deleteAvatar($path);
            }

            throw $error;
        }

        if ($previous !== null && $previous !== $path) {
            $this->deleteAvatar($previous);
        }

        return response()->json(['data' => ['avatar_url' => $this->avatarUrl($path), 'avatar_preset' => $preset, 'avatar_preset_country' => $presetCountry]]);
    }

    private function deleteAvatar(string $path): void
    {
        if (! str_starts_with($path, self::AVATAR_DIRECTORY.'/') && ! str_starts_with($path, 'https://')) {
            return;
        }

        try {
            app(PublicAssets::class)->delete($path);
        } catch (Throwable) {
            logger()->warning('An unused member avatar could not be removed.');
        }
    }

    public function logout(Request $request): JsonResponse
    {
        DB::table('member_api_tokens')->where('digest', hash('sha256', $request->bearerToken()))->delete();

        return response()->json(['data' => ['logged_out' => true]]);
    }

    public function password(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', $this->validatePasswordBytes(...)],
            'password' => ['required', 'string', 'min:8', 'confirmed', $this->validatePasswordBytes(...)],
        ]);

        DB::transaction(function () use ($request, $data): void {
            $member = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            if (! Hash::check($data['current_password'], $member->password)) {
                throw ValidationException::withMessages(['current_password' => '当前密码不正确。']);
            }

            $member->forceFill(['password' => $data['password'], 'temporary_password_expires_at' => null])->save();
            DB::table('member_api_tokens')->where('user_id', $member->id)->delete();
        }, 3);

        return response()->json(['data' => ['logged_out' => true]]);
    }

    public function paymentPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'string', $this->validatePasswordBytes(...)],
            'payment_password' => ['required', 'digits:6', 'confirmed'],
        ]);
        DB::transaction(function () use ($request, $data): void {
            $member = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            if (! Hash::check($data['current_password'], $member->password)) {
                throw ValidationException::withMessages(['current_password' => '当前密码不正确。']);
            }
            $member->forceFill(['payment_password' => $data['payment_password']])->save();
        }, 3);
        return response()->json(['data' => ['payment_password_set' => true]]);
    }

    private function normalizePhone(Request $request): void
    {
        if (is_string($request->input('phone'))) {
            $phone = preg_replace('/[\s()-]/', '', $request->input('phone'));
            $request->merge(['phone' => str_starts_with($phone, '+') ? $phone : '+'.$phone]);
        }
    }

    private function validatePasswordBytes(string $attribute, mixed $value, callable $fail): void
    {
        if (is_string($value) && (strlen($value) > 72 || str_contains($value, "\0"))) {
            $fail('密码最多支持 72 字节，且不能包含空字符。');
        }
    }

    private function session(User $member, int $status = 200): JsonResponse
    {
        $member->forceFill(['last_login_at' => now()])->save();
        return response()->json(['data' => [
            'access_token' => $member->issueApiToken(),
            'token_type' => 'Bearer',
            'expires_in' => 30 * 86400,
            'member' => $this->member($member),
        ]], $status)->header('Cache-Control', 'no-store');
    }

    private function member(User $member): array
    {
        return [
            'id' => $member->id,
            'name' => $member->name,
            'phone' => $member->phone,
            'avatar_url' => $this->avatarUrl($member->avatar_path),
            'avatar_preset' => $member->avatar_preset === null ? null : (int) $member->avatar_preset,
            'avatar_preset_country' => $member->avatar_preset_country,
            'avatar_country' => $member->avatar_country ?: ($member->phone_country ?: $member->registration_country),
            'invite_code' => $member->invite_code,
            'invite_url' => $member->inviteUrl(),
            'balance_cents' => $member->balance_cents,
            'currency' => 'USD',
            'password_reset_required' => $member->temporary_password_expires_at !== null,
            'payment_password_set' => $member->payment_password !== null,
            'created_at' => $member->created_at->toISOString(),
        ];
    }

    private function avatarUrl(?string $path): ?string
    {
        return $path === null || str_starts_with($path, 'https://') ? $path : '/storage/'.$path;
    }
}
