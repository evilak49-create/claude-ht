<?php

namespace App\Services;

use App\Models\DepositAddress;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class PaymentCustody
{
    public function configured(): bool
    {
        return filled(config('payments.custody_url')) || filled(config('payments.custody_token'));
    }

    public function available(): bool
    {
        $url = config('payments.custody_url');
        $token = config('payments.custody_token');

        return is_string($url) && filter_var($url, FILTER_VALIDATE_URL) !== false
            && parse_url($url, PHP_URL_SCHEME) === 'https'
            && ! parse_url($url, PHP_URL_USER) && ! parse_url($url, PHP_URL_PASS)
            && is_string($token) && $token !== ''
            && is_string(config('payments.webhook_secret')) && strlen(config('payments.webhook_secret')) >= 32;
    }

    public function provision(int $userId, string $network): array
    {
        return $this->verifiedAddress($network, $this->send('/addresses', "address:{$network}:{$userId}", [
            'network' => $network,
            'member_reference' => (string) $userId,
        ]));
    }

    public function keyReference(DepositAddress $source): string
    {
        if ($source->custody_key_reference !== null) {
            return $source->custody_key_reference;
        }

        $verified = $this->verifiedAddress($source->network, $this->send(
            '/addresses/resolve',
            "resolve-address:{$source->network}:{$source->user_id}",
            [
                'network' => $source->network,
                'member_reference' => (string) $source->user_id,
                'address' => $source->address,
            ],
        ));

        if ($verified['address'] !== $source->address) {
            throw new RuntimeException('The custody service did not verify the existing deposit address.');
        }

        DepositAddress::query()->whereKey($source->id)->whereNull('custody_key_reference')
            ->update(['custody_key_reference' => $verified['custody_key_reference']]);

        if ($source->refresh()->custody_key_reference !== $verified['custody_key_reference']) {
            throw new RuntimeException('The custody service returned a conflicting key reference.');
        }

        return $source->custody_key_reference;
    }

    public function sweep(string $reference, DepositAddress $source, array $transfer): bool
    {
        $response = $this->send('/sweeps', $reference, [
            'key_reference' => $this->keyReference($source),
            'fee_payer' => isset($transfer['funding_batch']) ? 'payout_account' : 'platform',
        ] + $transfer);

        return ($response['status'] ?? null) === 'waiting_fee';
    }

    public function checkDeposit(string $reference, array $target): void
    {
        $this->send('/deposit-checks', $reference, $target);
    }

    public function authorizeSweep(int $batch, array $target, #[\SensitiveParameter] string $suffix): void
    {
        $response = $this->send('/sweep-funding/authorize', "sweep-batch:{$batch}", ['key_suffix' => $suffix] + $target);
        if (($response['status'] ?? null) !== 'authorized') {
            throw new RuntimeException('The signer did not confirm sweep funding.');
        }
    }

    public function sweepProgress(int $batch, string $network): array
    {
        return $this->send('/sweep-funding/status', "sweep-batch:{$batch}", ['network' => $network], timeout: 6)['jobs'] ?? [];
    }

    public function enrollPayoutKey(string $network, string $address, #[\SensitiveParameter] string $keyPrefix, bool $replace = false): string
    {
        $reference = "payout-key:{$network}:{$address}";
        $response = $this->send($replace ? '/payout-keys/replace' : '/payout-keys', $reference, [
            'network' => $network, 'address' => $address, 'key_prefix' => $keyPrefix,
        ]);
        if (($response['key_reference'] ?? null) !== $reference) {
            throw new RuntimeException('The signer did not confirm the payout key reference.');
        }

        return $reference;
    }

    public function authorizePayout(string $reference, array $target, #[\SensitiveParameter] string $keySuffix): void
    {
        $response = $this->send('/payouts/authorize', $reference, ['key_suffix' => $keySuffix] + $target, timeout: 80);
        if (($response['status'] ?? null) !== 'queued') {
            throw new RuntimeException('The signer did not confirm the payout queue.');
        }
    }

    private function verifiedAddress(string $network, array $response): array
    {
        $address = $response['address'] ?? null;
        $keyReference = $response['key_reference'] ?? null;
        $normalized = is_string($address) ? ChainAddress::normalize($network, $address) : null;
        if ($normalized === null || ! is_string($keyReference) || ! preg_match('/\Akey_[a-zA-Z0-9_-]{8,80}\z/D', $keyReference)) {
            throw new RuntimeException('The custody service returned an invalid address or key reference.');
        }

        return ['address' => $normalized, 'custody_key_reference' => $keyReference];
    }

    private function send(string $path, string $reference, #[\SensitiveParameter] array $data, int $timeout = 12): array
    {
        if (! $this->available()) {
            throw new RuntimeException('The self-hosted custody service is not configured.');
        }

        try {
            $response = Http::withToken(config('payments.custody_token'))
                ->acceptJson()
                ->withHeader('Idempotency-Key', $reference)
                ->withOptions(['verify' => config('payments.custody_ca') ?: true])
                ->connectTimeout(5)
                ->timeout($timeout)
                ->withoutRedirecting()
                ->post(rtrim(config('payments.custody_url'), '/').$path, ['reference' => $reference] + $data);
        } catch (ConnectionException) {
            throw new RuntimeException("Custody service connection failed for {$path}.");
        }

        if ($path === '/payouts/authorize' && $response->status() === 422) {
            $message = match ($response->json('error')) {
                'payout_key_invalid' => '密钥和密钥密码拼接后不是有效的私钥。',
                'payout_key_mismatch' => '密钥密码与所选出款地址不匹配。',
                'payout_source_busy' => '该出款地址还有一笔交易待确认，请稍后再试。',
                'payout_fee_balance' => '该出款地址的链上手续费余额不足。',
                default => '签名服务未生成交易，请检查出款地址、链上余额和网络配置。',
            };

            throw ValidationException::withMessages(['mountedActions.0.data.key_suffix' => $message]);
        }

        if ($path === '/sweep-funding/authorize' && $response->status() === 422) {
            $message = match ($response->json('error')) {
                'payout_key_invalid', 'payout_key_mismatch' => '密钥与手续费分发地址不匹配，请检查后重试。',
                'invalid_sweep_funding' => '转入地址或币种与签名服务配置不匹配。',
                default => '手续费分发账户未在签名服务登记。',
            };
            throw ValidationException::withMessages(['keySuffix' => $message]);
        }

        if (! $response->successful()) {
            throw new RuntimeException("Custody service rejected {$path} (HTTP {$response->status()}).");
        }

        return (array) $response->json();
    }
}
