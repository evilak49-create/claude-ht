<?php

namespace App\Http\Controllers;

use App\Models\Administrator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;
use PragmaRX\Google2FAQRCode\Google2FA as QrCode;

class AdminSecurityController extends Controller
{
    public function show(Request $request, Google2FA $totp, QrCode $qr): Response
    {
        $admin = $this->current();
        $secret = null;
        $image = null;
        if (blank($admin->getAppAuthenticationSecret())) {
            if ($request->session()->get('admin.enrollment.account') !== $admin->getKey()) {
                $request->session()->put('admin.enrollment', [
                    'account' => $admin->getKey(),
                    'secret' => $totp->generateSecretKey(),
                ]);
            }
            $secret = $request->session()->get('admin.enrollment.secret');
            $inline = $qr->getQRCodeInline((string) config('app.name'), $admin->getAppAuthenticationHolderName(), $secret);
            $image = str_starts_with($inline, '<') ? 'data:image/svg+xml;base64,'.base64_encode($inline) : $inline;
        }

        return response()->view('filament.admin-security', ['admin' => $admin, 'secret' => $secret, 'image' => $image])
            ->header('Cache-Control', 'no-store, private');
    }

    public function update(Request $request, Google2FA $totp): RedirectResponse
    {
        $admin = $this->current();
        $needsBinding = blank($admin->getAppAuthenticationSecret());
        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:255'],
            'password' => [$admin->must_change_password || ! $needsBinding ? 'required' : 'nullable', 'string', 'max:72', 'confirmed', 'different:current_password', Password::min(12)],
            'code' => ['required', 'regex:/\A[0-9]{6}\z/'],
        ]);

        $admin->getConnection()->transaction(function () use ($admin, $data, $needsBinding, $request, $totp): void {
            $locked = Administrator::query()->lockForUpdate()->findOrFail($admin->getKey());
            abort_unless($locked->enabled && $locked->session_version === $admin->session_version, 403);
            if (! Hash::check($data['current_password'], $locked->password)) {
                throw ValidationException::withMessages(['current_password' => '当前密码不正确。']);
            }

            if ($needsBinding) {
                $secret = $request->session()->get('admin.enrollment.secret');
                $step = $request->session()->get('admin.enrollment.account') === $locked->getKey() && is_string($secret)
                    ? $totp->verifyKeyNewer($secret, $data['code'], 0, 1)
                    : false;
                if ($step === false || filled($locked->getAppAuthenticationSecret())) {
                    throw ValidationException::withMessages(['code' => '验证码无效，请刷新页面后重试。']);
                }
                $locked->forceFill(['totp_secret' => $secret, 'totp_last_step' => $step, 'requires_totp' => true]);
            } elseif (! $locked->consumeTotp($data['code'])) {
                throw ValidationException::withMessages(['code' => '验证码无效或已使用，请输入新的验证码。']);
            }

            if (filled($data['password'] ?? null)) {
                $locked->password = $data['password'];
                $locked->must_change_password = false;
            }
            $locked->session_version++;
            $locked->remember_token = null;
            $locked->save();
            $request->session()->put('admin.session_version', $locked->session_version);
        }, 3);

        $request->session()->forget(['admin.enrollment', 'password_hash_admin']);
        $request->session()->regenerate();
        Auth::guard('admin')->setUser($admin->refresh());

        return redirect('/admin');
    }

    private function current(): Administrator
    {
        $admin = Auth::guard('admin')->user();
        abort_unless($admin instanceof Administrator, 403);

        return $admin;
    }
}
