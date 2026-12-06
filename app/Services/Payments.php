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

    public function __construct(
        private Wallet $wallet,
        private PaymentGateway $gateway,
        private PaymentCustody $custody,
    ) {}

    public function getDepositAddress(int $userId, string $token, string $network): DepositAddress
    {
        $this->enabledMethods()->where('token', $token)->where('network', $network)->firstOrFail();
        $existing = DepositAddress::query()->where('user_id', $userId)->where('network', $network)->first();
        if ($existing) {
            return $existing;
        }

        $wallet = $this->custody->configured()
            ? $this->custody->provision($userId, $network)
            : ['address' => $this->gateway->provision($network, $userId)];

        try {
            $matched = DepositAddress::query()->createOrFirst(
                ['user_id' => $userId, 'network' => $network],
                $wallet,
            );
        } catch (UniqueConstraintViolationException) {
            throw new RuntimeException('The gateway returned a deposit address already assigned to another member.');
        }

        if ($matched->address !== $wallet['address']
            || (isset($wallet['custody_key_reference']) && $matched->custody_key_reference !== $wallet['custody_key_reference'])) {
            throw new RuntimeException('The gateway returned an inconsistent deposit address.');
        }

        return $matched;
    }

    public function enabledMethods(): Builder
    {
        return DepositMethod::query()->where('enabled', true)->where('token', 'USDT')
            ->whereIn('network', PaymentNetwork::query()->where('enabled', true)->select('code'));
    }

    public function depositChecksAvailable(): bool
    {
        return $this->custody->configured() ? $this->custody->available() : $this->gateway->available();
    }

    public function checkDeposit(string $reference, DepositAddress $source, DepositMethod $method, array $details): void
    {
        $service = $source->custody_key_reference !== null || $this->custody->configured()
            ? $this->custody : $this->gateway;
        $service->checkDeposit($reference, [
            'token' => $method->token,
            'network' => $source->network,
            'contract' => $method->contract,
            'address' => $source->address,
        ] + $details);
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
                    $deposit->fill(['status' => 'below_precision', 'sweep_status' => 'queued']);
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
        $settings ??= $this->withdrawalSetting($user);
        $fee = $settings->fee_type === 'percent' && $amountCents !== null
            ? intdiv($amountCents * $settings->fee_bps + 5000, 10000)
            : $settings->fee_cents;
        $received = $amountCents === null ? null : max(0, $amountCents - $fee);
        $splitPayoutAvailable = $this->custody->available()
            && \App\Models\PayoutAccount::query()->where('enabled', true)->where('uses_split_key', true)
                ->where('token', $user->payout_token ?: 'USDT')->where('network', $user->payout_network ?: 'BEP20')->exists();
        $enabled = $settings->enabled && ($splitPayoutAvailable || $this->gateway->available());

        return [
            'enabled' => $enabled,
            'token' => $user->payout_token ?: 'USDT',
            'network' => $user->payout_network ?: 'BEP20',
            'address' => $user->payout_address,
            'minimum_cents' => $settings->minimum_cents,
            'fee_cents' => $fee,
            'fee_type' => $settings->fee_type,
            'fee_bps' => (int) $settings->fee_bps,
            'payment_password_set' => $user->payment_password !== null,
            'amount_cents' => $amountCents,
            'received_amount_cents' => $received,
            'total_debit_cents' => $amountCents,
            'balance_cents' => $user->balance_cents,
            'can_submit' => $enabled && $user->payout_address !== null && $amountCents !== null
                && $amountCents >= $settings->minimum_cents && $amountCents <= $user->balance_cents && $received > 0,
        ];
    }

    private function withdrawalSetting(User $user, bool $lock = false): WithdrawalSetting
    {
        $query = WithdrawalSetting::query()->where('token', $user->payout_token ?: 'USDT')->where('network', $user->payout_network ?: 'BEP20');
        if ($lock) {
            $query->lockForUpdate();
        }
        return $query->first() ?? new WithdrawalSetting(['enabled' => false, 'minimum_cents' => 0, 'fee_cents' => 0, 'fee_type' => 'fixed']);
    }

    public function requestWithdrawal(int $userId, int $amount, string $confirmedAddress, int $confirmedFee, string $idempotencyKey, ?string $paymentPassword = null, ?string $token = null, ?string $network = null): array
    {
        return DB::transaction(function () use ($userId, $amount, $confirmedAddress, $confirmedFee, $idempotencyKey, $paymentPassword, $token, $network): array {
            $user = User::query()->lockForUpdate()->findOrFail($userId);
            $confirmedAddress = ChainAddress::normalize($network ?? $user->payout_network ?? 'BEP20', $confirmedAddress);
            $prior = Withdrawal::query()->where('user_id', $userId)->where('idempotency_key', $idempotencyKey)->first();
            if ($prior) {
                if ($prior->address !== $confirmedAddress || $prior->fee_cents !== $confirmedFee || $prior->total_debit_cents !== $amount || ($network && $prior->network !== $network) || ($token && $prior->token !== $token)) {
                    abort(409, '该请求标识已用于其他提现信息。');
                }

                return ['withdrawal' => $prior, 'balance_cents' => $user->balance_cents, 'created' => false];
            }

            $settings = $this->withdrawalSetting($user, lock: true);
            $quote = $this->quote($user, $amount, $settings);
            if ($confirmedAddress !== $quote['address'] || $confirmedFee !== $quote['fee_cents'] || ($network && $quote['network'] !== $network) || ($token && $quote['token'] !== $token)) {
                return ['quote' => $quote];
            }
            if (! $quote['enabled']) {
                throw ValidationException::withMessages(['amount_cents' => '提现暂未开放。']);
            }
            if ($quote['address'] === null) {
                throw ValidationException::withMessages(['address' => '请先绑定收款地址。']);
            }
            if ($amount < $quote['minimum_cents']) {
                throw ValidationException::withMessages(['amount_cents' => '提现金额低于最低提现金额。']);
            }
            if (! $quote['can_submit']) {
                throw ValidationException::withMessages(['amount_cents' => '可用余额不足以支付提现金额和手续费。']);
            }

            if ($paymentPassword !== null && (! $user->payment_password || ! \Illuminate\Support\Facades\Hash::check($paymentPassword, $user->payment_password))) {
                throw ValidationException::withMessages(['payment_password' => $user->payment_password ? '支付密码不正确。' : '请先设置支付密码。']);
            }
            abort_if($user->disabled_at !== null, 403);
            $withdrawal = Withdrawal::query()->create([
                'user_id' => $userId,
                'idempotency_key' => $idempotencyKey,
                'address' => $quote['address'],
                'amount_cents' => $quote['received_amount_cents'],
                'token' => $quote['token'], 'network' => $quote['network'],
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

    public function approve(int $id, ?int $administrator = null, ?int $payoutAccountId = null, #[\SensitiveParameter] ?string $keySuffix = null): void
    {
        $order = Withdrawal::query()->findOrFail($id);
        $accounts = \App\Models\PayoutAccount::query()->where('token', $order->token)->where('network', $order->network)->where('enabled', true);
        $account = $payoutAccountId === null ? $accounts->where('is_default', true)->first() : $accounts->find($payoutAccountId);
        if (! $account || ($account->available_cents !== null && $account->available_cents < $order->amount_cents)) {
            throw ValidationException::withMessages(['payout_account_id' => '请选择有足够余额且匹配币种和网络的出款地址。']);
        }
        if ($account->uses_split_key) {
            $this->approveSplitPayout($order, $account, $administrator, $keySuffix);

            return;
        }
        if ($keySuffix !== null) {
            throw ValidationException::withMessages(['mountedActions.0.data.key_suffix' => '请先为该出款地址登记密钥前半段。']);
        }
        if (! $this->gateway->available()) {
            throw ValidationException::withMessages(['status' => '请先配置支付网关。']);
        }
        $this->reservePayout($order, $account, $administrator);
    }

    private function approveSplitPayout(Withdrawal $order, \App\Models\PayoutAccount $account, ?int $administrator, #[\SensitiveParameter] ?string $keySuffix): void
    {
        if (! $this->custody->available() || $keySuffix === null || $keySuffix === '' || $order->token !== 'USDT') {
            throw ValidationException::withMessages(['mountedActions.0.data.key_suffix' => '请核对签名服务配置并输入密钥密码。']);
        }
        $this->reservePayout($order, $account, $administrator);

        try {
            $this->custody->authorizePayout("withdrawal:{$order->id}", [
                'token' => $order->token, 'network' => $order->network, 'amount_cents' => $order->amount_cents,
                'address' => $order->address, 'source_address' => $account->address,
            ], $keySuffix);
        } catch (ValidationException $exception) {
            Withdrawal::query()->whereKey($order->id)->whereIn('status', ['transfer', 'verify'])->update([
                'status' => 'review', 'payout_account_id' => null, 'reviewed_by' => null,
                'reviewed_at' => null, 'next_attempt_at' => null,
            ]);

            throw $exception;
        } catch (\RuntimeException) {
            Withdrawal::query()->whereKey($order->id)->where('status', 'transfer')->update(['status' => 'verify']);
            throw ValidationException::withMessages(['mountedActions.0.data.key_suffix' => '签名服务响应未确认，订单已标记为出款待核对。']);
        }
    }

    private function reservePayout(Withdrawal $order, \App\Models\PayoutAccount $account, ?int $administrator): void
    {
        $updated = Withdrawal::query()->whereKey($order->id)->where('status', 'review')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('payout_accounts')->where('id', $account->id)->where('enabled', true))
            ->update([
                'status' => 'transfer', 'payout_account_id' => $account->id,
                'reviewed_by' => $administrator, 'reviewed_at' => now(),
                'next_attempt_at' => $account->uses_split_key ? now()->addMinutes(5) : null,
            ]);

        abort_unless($updated === 1, 409, '提现状态或付款账户已经更新。');
    }

    public function reject(int $id, string $reason, ?int $administrator = null): void
    {
        $this->updateWithdrawal($id, 'review', 'rejected', failureReason: $reason, administrator: $administrator);
    }

    public function cancel(int $id, string $reason, ?int $administrator = null, bool $refund = true): void
    {
        $this->updateWithdrawal($id, 'review', 'cancelled', failureReason: $reason, administrator: $administrator, refund: $refund);
    }

    public function receivePayout(array $event): void
    {
        $id = (int) substr($event['reference'], strlen('withdrawal:'));
        $order = Withdrawal::query()->findOrFail($id);
        if (
            $order->address !== ChainAddress::normalize($order->network, $event['address'])
            || $order->amount_cents !== $event['amount_cents']
        ) {
            abort(409, '提现回调与原申请的收款地址或金额不一致。');
        }

        $this->updateWithdrawal($id, $order->status === 'verify' ? 'verify' : 'transfer', $event['status'], $event['transaction_hash'] ?? null, $event['failure_reason'] ?? null);
    }

    private function updateWithdrawal(
        int $id,
        string $expected,
        string $status,
        ?string $transactionHash = null,
        ?string $failureReason = null,
        ?int $administrator = null,
        bool $refund = true,
    ): void {
        $userId = Withdrawal::query()->findOrFail($id)->user_id;
        DB::transaction(function () use ($id, $userId, $expected, $status, $transactionHash, $failureReason, $administrator, $refund): void {
            User::query()->lockForUpdate()->findOrFail($userId);
            $withdrawal = Withdrawal::query()->lockForUpdate()->findOrFail($id);
            if ($withdrawal->status === $status && $withdrawal->transaction_hash === $transactionHash
                && ($expected === 'review' || $withdrawal->next_attempt_at !== null)) {
                return;
            }
            if ($withdrawal->status !== $expected || (in_array($expected, ['transfer', 'verify'], true) && $withdrawal->next_attempt_at === null)) {
                abort(409, '提现状态已经更新。');
            }
            if (in_array($status, ['failed', 'cancelled'], true) && $refund) {
                $entry = $this->wallet->credit($userId, $withdrawal->total_debit_cents, 'withdrawal_refund', "withdrawal:{$withdrawal->id}", [
                    'withdrawal_id' => $withdrawal->id,
                ]);
                $withdrawal->refund_wallet_entry_id = $entry->id;
            }
            if ($expected === 'review') {
                $withdrawal->fill(['reviewed_by' => $administrator, 'reviewed_at' => now()]);
            }
            $withdrawal->fill(['status' => $status, 'transaction_hash' => $transactionHash, 'failure_reason' => $failureReason]);
            if ($status === 'completed') {
                $withdrawal->completed_at = now();
            }
            $withdrawal->save();
        }, 5);
    }
}
