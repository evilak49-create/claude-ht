<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\BusinessRule;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class IdempotentMemberRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header('Idempotency-Key');
        if (! is_string($key) || ! preg_match('/\A[A-Za-z0-9._:-]{8,100}\z/', $key)) {
            throw ValidationException::withMessages(['idempotency_key' => '请提供 8 到 100 字符的 Idempotency-Key。']);
        }

        $userId = $request->user()->id;
        $identity = ['user_id' => $userId, 'operation' => $request->route()->uri(), 'request_key' => $key];
        $input = $this->canonicalize($request->all());
        if ($parameters = $request->route()->originalParameters()) {
            $input = ['parameters' => $parameters, 'body' => $input];
        }
        $fingerprint = hash_hmac('sha256', json_encode($input, JSON_THROW_ON_ERROR), config('app.key'));

        return DB::transaction(function () use ($request, $next, $userId, $identity, $fingerprint): Response {
            User::query()->lockForUpdate()->findOrFail($userId);
            $existing = DB::table('member_requests')->where($identity)->first();

            if ($existing) {
                if (! hash_equals($existing->fingerprint, $fingerprint)) {
                    throw new BusinessRule('idempotency_conflict', '此请求编号已用于其他提交。');
                }

                return response($existing->response, $existing->status)
                    ->header('Content-Type', 'application/json')
                    ->header('Idempotency-Replayed', 'true');
            }

            $response = $next($request);
            if ($response->isSuccessful()) {
                DB::table('member_requests')->insert($identity + [
                    'fingerprint' => $fingerprint,
                    'status' => $response->getStatusCode(),
                    'response' => $response->getContent(),
                    'created_at' => now(),
                ]);
            }

            return $response;
        }, 3);
    }

    private function canonicalize(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(fn ($item) => is_array($item) ? $this->canonicalize($item) : $item, $value);
    }
}
