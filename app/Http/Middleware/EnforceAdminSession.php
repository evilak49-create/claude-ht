<?php

namespace App\Http\Middleware;

use App\Models\Administrator;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnforceAdminSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('admin');
        $admin = $guard->user();
        if (! $admin instanceof Administrator) {
            return $request->expectsJson()
                ? response()->json(['message' => '请先登录后台。'], 401)
                : redirect()->guest(route('filament.admin.auth.login'));
        }

        if (! $admin->canSignInFrom($request->ip())
            || (int) $request->session()->get('admin.session_version', 0) !== $admin->session_version) {
            $guard->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson()
                ? response()->json(['message' => '后台登录已失效。'], 401)
                : redirect()->route('filament.admin.auth.login');
        }

        if ($admin->needsSecuritySetup() && ! $request->routeIs('admin.security.*', 'filament.admin.auth.logout')) {
            return $request->expectsJson()
                ? response()->json(['message' => '请先完成账号安全设置。'], 403)
                : redirect()->route('admin.security.setup');
        }

        return $next($request);
    }
}
