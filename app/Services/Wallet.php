<?php

namespace App\Services;

use App\Models\User;
use App\Models\WalletEntry;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class Wallet
{
    public const INCOME_TYPES = ['rental', 'investment', 'commission', 'activity_reward'];

    public function credit(int $userId, int $cents, string $type, string $reference, array $metadata = []): WalletEntry
    {
        return $this->post($userId, $cents, 1, $type, $reference, $metadata);
    }

    public function debit(int $userId, int $cents, string $type, string $reference, array $metadata = []): WalletEntry
    {
        return $this->post($userId, $cents, -1, $type, $reference, $metadata);
    }

    private function post(int $userId, int $cents, int $direction, string $type, string $reference, array $metadata): WalletEntry
    {
        if ($cents < 1) {
            throw new InvalidArgumentException('Wallet amounts must be positive cents.');
        }

        return DB::transaction(function () use ($userId, $cents, $direction, $type, $reference, $metadata): WalletEntry {
            $user = User::query()->lockForUpdate()->findOrFail($userId);
            $amount = $cents * $direction;
            $existing = WalletEntry::query()->where([
                'user_id' => $userId,
                'type' => $type,
                'reference' => $reference,
            ])->first();

            if ($existing) {
                if ($existing->amount_cents !== $amount) {
                    throw new LogicException('Wallet reference reused with a different amount.');
                }

                return $existing;
            }

            if ($direction < 0 && $user->balance_cents < $cents) {
                throw new BusinessRule('insufficient_balance', '可用余额不足。', ['balance_cents' => $user->balance_cents]);
            }

            $balance = $user->balance_cents + $amount;
            $user->forceFill(['balance_cents' => $balance])->save();

            return WalletEntry::query()->create([
                'user_id' => $userId,
                'type' => $type,
                'reference' => $reference,
                'amount_cents' => $amount,
                'balance_after_cents' => $balance,
                'metadata' => $metadata,
            ]);
        }, 3);
    }
}
