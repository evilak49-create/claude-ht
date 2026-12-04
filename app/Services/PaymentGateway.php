<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class PaymentGateway
{
    public function available(): bool
    {
        $url = config('payments.gateway_url');
        $token = config('payments.gateway_token');
        $secret = config('payments.webhook_secret');

        return is_string($url) && filter_var($url, FILTER_VALIDATE_URL) !== false
            && parse_url($url, PHP_URL_SCHEME) === 'https'
            && is_string($token) && $token !== ''
            && is_string($secret) && strlen($secret) >= 32;
    }

    public function provision(string $network, int $userId): string
    {
        $response = $this->send('/addresses', "address:{$network}:{$userId}", [
            'network' => $network,
            'member_reference' => (string) $userId,
        ]);
        $address = $response['address'] ?? null;
        $normalized = is_string($address) ? ChainAddress::normalize($network, $address) : null;
        if ($normalized === null) {
            throw new RuntimeException('The payment gateway returned an invalid deposit address.');
        }

        return $normalized;
    }

    public function payout(string $reference, array $transfer): void
    {
        $this->send('/payouts', $reference, $transfer);
    }

    public function sweep(string $reference, array $transfer): void
    {
        $this->send('/sweeps', $reference, $transfer);
    }

    public function checkDeposit(string $reference, array $target): void
    {
        $this->send('/deposit-checks', $reference, $target);
    }

    private function send(string $path, string $reference, array $payload): array
    {
        if (! $this->available()) {
            throw new RuntimeException('The payment gateway has not been configured.');
        }

        try {
            $response = Http::withToken(config('payments.gateway_token'))
                ->acceptJson()
                ->withHeader('Idempotency-Key', $reference)
                ->connectTimeout(5)
                ->timeout(12)
                ->withoutRedirecting()
                ->post(rtrim(config('payments.gateway_url'), '/').$path, ['reference' => $reference] + $payload);
        } catch (ConnectionException $exception) {
            throw new RuntimeException("Payment gateway connection failed for {$path}.", previous: $exception);
        }

        if (! $response->successful()) {
            throw new RuntimeException("Payment gateway rejected {$path} (HTTP {$response->status()}).");
        }

        return (array) $response->json();
    }
}
