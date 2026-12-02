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

        if (! $member) {
            return response()->json(['code' => 'unauthenticated', 'message' => '请先登录。'], 401);
        }

        $request->setUserResolver(fn () => $member);

        $response = $next($request);
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
