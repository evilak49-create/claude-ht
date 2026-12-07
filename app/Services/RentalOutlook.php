<?php

namespace App\Services;

use App\Models\SystemConfiguration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class RentalOutlook
{
    private const OAUTH = 'https://login.microsoftonline.com/consumers/oauth2/v2.0/';

    public const GRAPH = 'https://graph.microsoft.com/v1.0/';

    public const CONFIGURATION = 'rentals.outlook';

    public function settings(): array
    {
        return SystemConfiguration::read(self::CONFIGURATION) ?? config('rental-mail.outlook');
    }

    public function configured(): bool
    {
        $settings = $this->settings();

        return filled($settings['client_id'] ?? null) && filled($settings['client_secret'] ?? null);
    }

    public function authorize(int $user, int $project, string $email): string
    {
        if (! $this->configured()) {
            throw new BusinessRule('outlook_unavailable', 'Outlook 邮箱授权暂不可用。');
        }
        $state = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        Cache::put('rental-outlook-state:'.$state, compact('user', 'project', 'email', 'verifier'), now()->addMinutes(15));

        return self::OAUTH.'authorize?'.http_build_query([
            'client_id' => $this->settings()['client_id'], 'response_type' => 'code',
            'redirect_uri' => $this->redirectUri(), 'scope' => 'User.Read Mail.Read offline_access',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256', 'state' => $state, 'login_hint' => $email, 'prompt' => 'select_account',
        ], encoding_type: PHP_QUERY_RFC3986);
    }

    public function context(string $state): ?array
    {
        if (! preg_match('/\A[0-9a-f]{64}\z/', $state)) {
            return null;
        }

        return Cache::lock('rental-outlook-callback:'.$state, 15)->get(fn () => Cache::pull('rental-outlook-state:'.$state)) ?: null;
    }

    public function exchange(array $context, string $code): void
    {
        $token = $this->token([
            'grant_type' => 'authorization_code', 'code' => $code,
            'redirect_uri' => $this->redirectUri(), 'code_verifier' => $context['verifier'],
        ]);
        $profile = Http::acceptJson()->withoutRedirecting()->timeout(10)->withToken($token['access_token'])
            ->get(self::GRAPH.'me', ['$select' => 'mail,userPrincipalName'])->throw()->json();
        $email = $context['email'];
        if (! in_array($email, array_map('strtolower', array_filter([
            $profile['mail'] ?? null, $profile['userPrincipalName'] ?? null,
        ])), true) || blank($token['refresh_token'] ?? null)) {
            throw new RuntimeException('Outlook mailbox confirmation failed.');
        }

        Cache::put($this->credentialKey($context['user'], $context['project'], $email),
            Crypt::encrypt(['refresh_token' => $token['refresh_token']]), now()->addMinutes(30));
    }

    public function credential(int $user, int $project, string $email): ?array
    {
        $encrypted = Cache::get($this->credentialKey($user, $project, $email));

        return $encrypted ? Crypt::decrypt($encrypted) : null;
    }

    public function refresh(string $refreshToken): array
    {
        return $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken]);
    }

    private function credentialKey(int $user, int $project, string $email): string
    {
        return 'rental-outlook-grant:'.hash('sha256', "$user:$project:$email");
    }

    public function redirectUri(): string
    {
        return rtrim(config('app.url'), '/').'/api/v1/rentals/outlook/callback';
    }

    private function token(array $parameters): array
    {
        $settings = $this->settings();

        return Http::asForm()->acceptJson()->withoutRedirecting()->timeout(10)->post(self::OAUTH.'token', $parameters + $settings)->throw()->json();
    }
}
