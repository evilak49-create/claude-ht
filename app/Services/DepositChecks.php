<?php

namespace App\Services;

use App\Jobs\CheckDepositChain;
use App\Models\Deposit;
use App\Models\DepositAddress;
use App\Models\DepositCheck;
use Illuminate\Support\Facades\DB;

class DepositChecks
{
    public function __construct(private Payments $payments) {}

    public static function timeout(): int
    {
        return max(15, min(3600, (int) (\App\Models\SystemConfiguration::read('deposit_check')['timeout_seconds'] ?? 180)));
    }

    public function start(int $member, string $token, string $network): array
    {
        $method = $this->payments->enabledMethods()->where(['token' => $token, 'network' => $network])->firstOrFail();

        return DB::transaction(function () use ($member, $method, $network): array {
            $address = DepositAddress::query()->where(['user_id' => $member, 'network' => $network])
                ->lockForUpdate()->firstOrFail();
            $check = $this->latest($address->id, $method->id);
            if ($check && in_array(($state = $this->status($check))['status'], ['checking', 'chain_pending'], true)) {
                return $state;
            }

            $cursor = Deposit::query()->where(['deposit_address_id' => $address->id, 'deposit_method_id' => $method->id])
                ->when(! $check, fn ($query) => $query->where('credited_at', '<', now()->subSeconds(self::timeout())))
                ->max('wallet_entry_id') ?? 0;
            $check = DepositCheck::query()->create([
                'deposit_address_id' => $address->id,
                'deposit_method_id' => $method->id,
                'credit_cursor' => $cursor,
                'expires_at' => now()->addSeconds(self::timeout()),
            ]);
            CheckDepositChain::dispatch($check->id, $check->expires_at->timestamp)->beforeCommit();

            return $this->status($check);
        }, 5);
    }

    public function current(int $member, string $token, string $network): ?array
    {
        $check = DepositCheck::query()->whereHas('depositAddress', fn ($query) => $query->where('user_id', $member))
            ->whereHas('method', fn ($query) => $query->where(['token' => $token, 'network' => $network]))
            ->latest('id')->first();

        return $check ? $this->status($check) : null;
    }

    private function latest(int $address, int $method): ?DepositCheck
    {
        return DepositCheck::query()->where(['deposit_address_id' => $address, 'deposit_method_id' => $method])
            ->latest('id')->first();
    }

    private function status(DepositCheck $check): array
    {
        $deposits = Deposit::query()->where([
            'deposit_address_id' => $check->deposit_address_id,
            'deposit_method_id' => $check->deposit_method_id,
        ]);
        $credit = (clone $deposits)->where('status', 'credited')->where('wallet_entry_id', '>', $check->credit_cursor)
            ->oldest('wallet_entry_id')->first();
        $state = $credit ? 'credited' : 'checking';
        if (! $credit && now()->gte($check->expires_at)) {
            $seen = $deposits->where('status', 'confirming')->where('created_at', '>=', $check->created_at->copy()->subSeconds((int) $check->created_at->diffInSeconds($check->expires_at)))->exists();
            $state = $seen ? 'chain_pending' : 'timed_out';
        }

        return ['status' => $state, 'amount_cents' => $credit?->amount_cents];
    }
}
