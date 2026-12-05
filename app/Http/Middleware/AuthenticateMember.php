<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateMember
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        $member = is_string($token) && preg_match('/\A[0-9a-f]{64}\z/', $token)
            ? User::query()->whereExists(function ($tokens) use ($token) {
                $tokens->selectRaw('1')->from('member_api_tokens')
                    ->whereColumn('member_api_tokens.user_id', 'users.id')
                    ->where('digest', hash('sha256', $token))
                    ->where('expires_at', '>', now());
            })->first()
            : null;

        if (! $member || $member->disabled_at || $member->temporary_password_expires_at?->isPast()) {
            return response()->json(['code' => 'unauthenticated', 'message' => '请先登录。'], 401);
        }

        if ($member->temporary_password_expires_at && ! ($request->is('api/v1/me/password') || $request->is('api/v1/me') || $request->is('api/v1/auth/logout'))) {
            return response()->json(['code' => 'password_reset_required', 'message' => '请先设置新的登录密码。'], 403);
        }

        $request->setUserResolver(fn () => $member);

        $response = $next($request);
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
