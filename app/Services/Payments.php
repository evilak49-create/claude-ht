<?php

namespace App\Services;

use App\Models\Deposit;
use App\Models\DepositAddress;
use App\Models\DepositMethod;
use App\Models\PaymentNetwork;
use App\Models\User;
use App\Models\Withdrawal;
use App\Models\WithdrawalSetting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class Payments
{
    public const MAX_AMOUNT_CENTS = 999999999999;

    public function __construct(private Wallet $wallet, private PaymentGateway $gateway) {}

    public function getDepositAddress(int $userId, string $token, string $network): DepositAddress
    {
        $this->enabledMethods()->where('token', $token)->where('network', $network)->firstOrFail();
        $existing = DepositAddress::query()->where('user_id', $userId)->where('network', $network)->first();
        if ($existing) {
            return $existing;
        }

        $address = $this->gateway->provision($network, $userId);

        try {
            $matched = DepositAddress::query()->createOrFirst(
                ['user_id' => $userId, 'network' => $network],
                ['address' => $address],
            );
        } catch (UniqueConstraintViolationException) {
            throw new RuntimeException('The gateway returned a deposit address already assigned to another member.');
        }

        if ($matched->address !== $address) {
            throw new RuntimeException('The gateway returned an inconsistent deposit address.');
        }

        return $matched;
    }

    public function enabledMethods(): Builder
    {
        return DepositMethod::query()->where('enabled', true)
            ->whereIn('network', PaymentNetwork::query()->where('enabled', true)->select('code'));
    }

    public function receiveDeposit(array $event): void
    {
        $network = $event['network'];
        $address = DepositAddress::query()->where('network', $network)
            ->where('address', ChainAddress::normalize($network, $event['address']))->firstOrFail();
        $method = DepositMethod::query()->where('network', $network)->where('token', $event['token'])
            ->where('contract', ChainAddress::normalize($network, $event['contract']))->firstOrFail();
        $amount = rtrim(rtrim(str_contains($event['amount'], '.') ? $event['amount'] : $event['amount'].'.0', '0'), '.');
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $amountCents = (int) $whole * 100 + (int) substr(str_pad($fraction, 2, '0'), 0, 2);
        if ($amount === '0' || $amountCents > self::MAX_AMOUNT_CENTS) {
            throw ValidationException::withMessages(['amount' => '充值金额超出范围。']);
        }

        DB::transaction(function () use ($event, $amount, $amountCents, $address, $method, $network): void {
            User::query()->lockForUpdate()->findOrFail($address->user_id);
            $deposit = Deposit::query()->createOrFirst([
                'network' => $network,
                'transaction_hash' => $event['transaction_hash'],
                'transfer_index' => $event['transfer_index'],
            ], [
                'user_id' => $address->user_id,
                'deposit_method_id' => $method->id,
                'deposit_address_id' => $address->id,
                'amount' => $amount,
                'amount_cents' => $amountCents,
                'confirmations' => $event['confirmations'],
                'required_confirmations' => $method->confirmations,
                'status' => 'confirming',
            ]);
            if ($deposit->deposit_address_id !== $address->id || $deposit->deposit_method_id !== $method->id || $deposit->amount !== $amount) {
                abort(409, '充值交易标识与已有记录不一致。');
            }
            if ($deposit->status !== 'confirming') {
                return;
            }

            $deposit->confirmations = max($deposit->confirmations, $event['confirmations']);
            if ($deposit->confirmations >= $deposit->required_confirmations) {
                if ($deposit->amount_cents === 0) {
                    $deposit->status = 'below_precision';
                } else {
                    $entry = $this->wallet->credit($address->user_id, $deposit->amount_cents, 'deposit', "deposit:{$deposit->id}", [
                        'deposit_id' => $deposit->id,
                        'token' => $method->token,
                        'network' => $network,
                    ]);
                    $deposit->fill(['status' => 'credited', 'wallet_entry_id' => $entry->id, 'credited_at' => now(), 'sweep_status' => 'queued']);
                }
            }
            $deposit->save();
        }, 5);
    }

    public function quote(User $user, ?int $amountCents = null, ?WithdrawalSetting $settings = null): array
    {
        $settings ??= WithdrawalSetting::query()->findOrFail(1);
        $total = $amountCents !== null ? $amountCents + $settings->fee_cents : null;
        $enabled = $settings->enabled && $this->gateway->available();

        return [
            'enabled' => $enabled,
            'token' => 'USDT',
            'network' => 'BEP20',
            'address' => $user->payout_address,
            'minimum_cents' => $settings->minimum_cents,
            'fee_cents' => $settings->fee_cents,
            'amount_cents' => $amountCents,
            'received_amount_cents' => $amountCents,
            'total_debit_cents' => $total,
            'balance_cents' => $user->balance_cents,
            'can_submit' => $enabled && $user->payout_address !== null && $amountCents !== null
                && $amountCents >= $settings->minimum_cents && $total <= $user->balance_cents,
        ];
    }

    public function requestWithdrawal(int $userId, int $amount, string $confirmedAddress, int $confirmedFee, string $idempotencyKey): array
    {
        return DB::transaction(function () use ($userId, $amount, $confirmedAddress, $confirmedFee, $idempotencyKey): array {
            $user = User::query()->lockForUpdate()->findOrFail($userId);
            $confirmedAddress = ChainAddress::normalize('BEP20', $confirmedAddress);
            $prior = Withdrawal::query()->where('user_id', $userId)->where('idempotency_key', $idempotencyKey)->first();
            if ($prior) {
                if ($prior->address !== $confirmedAddress || $prior->fee_cents !== $confirmedFee || $prior->amount_cents !== $amount) {
                    abort(409, '该请求标识已用于其他提现信息。');
                }

                return ['withdrawal' => $prior, 'balance_cents' => $user->balance_cents, 'created' => false];
            }

            $settings = WithdrawalSetting::query()->lockForUpdate()->findOrFail(1);
            $quote = $this->quote($user, $amount, $settings);
            if ($confirmedAddress !== $quote['address'] || $confirmedFee !== $quote['fee_cents']) {
                return ['quote' => $quote];
            }
            if (! $quote['enabled']) {
                throw ValidationException::withMessages(['amount_cents' => '提现暂未开放。']);
            }
            if ($quote['address'] === null) {
                throw ValidationException::withMessages(['address' => '请先绑定 BEP20 收款地址。']);
            }
            if ($amount < $quote['minimum_cents']) {
                throw ValidationException::withMessages(['amount_cents' => '提现金额低于最低提现金额。']);
            }
            if (! $quote['can_submit']) {
                throw ValidationException::withMessages(['amount_cents' => '可用余额不足以支付提现金额和手续费。']);
            }

            $withdrawal = Withdrawal::query()->create([
                'user_id' => $userId,
                'idempotency_key' => $idempotencyKey,
                'address' => $quote['address'],
                'amount_cents' => $amount,
                'fee_cents' => $quote['fee_cents'],
                'total_debit_cents' => $quote['total_debit_cents'],
                'status' => 'review',
            ]);
            $entry = $this->wallet->debit($userId, $withdrawal->total_debit_cents, 'withdrawal', "withdrawal:{$withdrawal->id}", [
                'withdrawal_id' => $withdrawal->id,
            ]);
            $withdrawal->update(['wallet_entry_id' => $entry->id]);

            return ['withdrawal' => $withdrawal, 'balance_cents' => $user->balance_cents - $withdrawal->total_debit_cents, 'created' => true];
        }, 5);
    }

    public function approve(int $id, ?int $administrator = null): void
    {
        if (! $this->gateway->available()) {
            throw ValidationException::withMessages(['status' => '请先配置支付网关。']);
        }

        $updated = Withdrawal::query()->whereKey($id)->where('status', 'review')->update([
            'status' => 'transfer',
            'reviewed_by' => $administrator,
            'reviewed_at' => now(),
        ]);
        abort_unless($updated === 1, 409, '提现状态已经更新。');
    }

    public function reject(int $id, string $reason, ?int $administrator = null): void
    {
        $this->updateWithdrawal($id, 'review', 'failed', failureReason: $reason, administrator: $administrator);
    }

    public function receivePayout(array $event): void
    {
        $id = (int) substr($event['reference'], strlen('withdrawal:'));
        $order = Withdrawal::query()->findOrFail($id);
        if (
            $order->address !== ChainAddress::normalize('BEP20', $event['address'])
            || $order->amount_cents !== $event['amount_cents']
        ) {
            abort(409, '提现回调与原申请的收款地址或金额不一致。');
        }

        $this->updateWithdrawal($id, 'transfer', $event['status'], $event['transaction_hash'] ?? null, $event['failure_reason'] ?? null);
    }

    private function updateWithdrawal(
        int $id,
        string $expected,
        string $status,
        ?string $transactionHash = null,
        ?string $failureReason = null,
        ?int $administrator = null,
    ): void {
        $userId = Withdrawal::query()->findOrFail($id)->user_id;
        DB::transaction(function () use ($id, $userId, $expected, $status, $transactionHash, $failureReason, $administrator): void {
            User::query()->lockForUpdate()->findOrFail($userId);
            $withdrawal = Withdrawal::query()->lockForUpdate()->findOrFail($id);
            if ($withdrawal->status === $status && $withdrawal->transaction_hash === $transactionHash
                && ($expected === 'review' || $withdrawal->next_attempt_at !== null)) {
                return;
            }
            if ($withdrawal->status !== $expected || ($expected === 'transfer' && $withdrawal->next_attempt_at === null)) {
                abort(409, '提现状态已经更新。');
            }
            if ($status === 'failed') {
                $entry = $this->wallet->credit($userId, $withdrawal->total_debit_cents, 'withdrawal_refund', "withdrawal:{$withdrawal->id}", [
                    'withdrawal_id' => $withdrawal->id,
                ]);
                $withdrawal->refund_wallet_entry_id = $entry->id;
            }
            if ($expected === 'review') {
                $withdrawal->fill(['reviewed_by' => $administrator, 'reviewed_at' => now()]);
            }
            $withdrawal->fill(['status' => $status, 'transaction_hash' => $transactionHash, 'failure_reason' => $failureReason])->save();
        }, 5);
    }
}
