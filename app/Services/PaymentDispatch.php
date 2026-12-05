<?php

namespace App\Services;

use App\Models\Deposit;
use App\Models\PaymentNetwork;
use App\Models\Withdrawal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PaymentDispatch
{
    public function __construct(private PaymentGateway $gateway) {}

    public function run(): void
    {
        if (! $this->gateway->available()) {
            return;
        }

        Withdrawal::query()->where('status', 'transfer')->where('next_attempt_at', '<=', now())->update(['status' => 'verify']);
        $withdrawals = Withdrawal::query()->where('status', 'transfer')->whereNull('next_attempt_at');
        $this->due(clone $withdrawals, 'next_attempt_at')->oldest('id')->limit(15)->get()
            ->each(function (Withdrawal $withdrawal) use ($withdrawals): void {
                $claimed = $this->due((clone $withdrawals)->whereKey($withdrawal->id), 'next_attempt_at')
                    ->update(['next_attempt_at' => now()->addMinutes(5)]);
                if ($claimed === 0) {
                    return;
                }
                try {
                    $this->gateway->payout("withdrawal:{$withdrawal->id}", [
                        'token' => $withdrawal->token,
                        'network' => $withdrawal->network,
                        'address' => $withdrawal->address,
                        'amount_cents' => $withdrawal->amount_cents,
                        'source_address' => $withdrawal->payoutAccount?->address,
                        'signing_account' => $withdrawal->payoutAccount?->signing_account,
                    ]);
                } catch (RuntimeException $exception) {
                    report($exception);
                }
            });

        $deposits = Deposit::query()->whereIn('sweep_status', ['queued', 'sending'])
            ->whereNotNull('sweep_batch_id')->whereNotNull('sweep_destination');
        $this->due(clone $deposits, 'sweep_next_attempt_at')->oldest('id')->limit(15)->get()
            ->each(function (Deposit $deposit) use ($deposits): void {
                $destination = $deposit->sweep_destination;
                $claimed = $this->due((clone $deposits)->whereKey($deposit->id), 'sweep_next_attempt_at')->update([
                    'sweep_destination' => $destination,
                    'sweep_status' => 'sending',
                    'sweep_next_attempt_at' => now()->addMinutes(5),
                ]);
                if ($claimed === 0) {
                    return;
                }
                try {
                    $this->gateway->sweep("sweep:{$deposit->id}:{$deposit->sweep_attempt}", [
                        'token' => $deposit->method->token,
                        'network' => $deposit->network,
                        'contract' => $deposit->method->contract,
                        'address' => $destination,
                        'source_address' => $deposit->depositAddress->address,
                        'source_transaction_hash' => $deposit->transaction_hash,
                        'source_transfer_index' => $deposit->transfer_index,
                        'amount' => $deposit->amount,
                    ]);
                } catch (RuntimeException $exception) {
                    report($exception);
                }
            });
    }

    public function retrySweep(int $id): void
    {
        Deposit::query()->whereKey($id)->where('sweep_status', 'failed')->whereNotNull('sweep_batch_id')->update([
            'sweep_attempt' => DB::raw('sweep_attempt + 1'),
            'sweep_status' => 'queued',
            'sweep_transaction_hash' => null,
            'sweep_next_attempt_at' => null,
        ]);
    }

    public function receiveSweep(array $event): void
    {
        [, $id, $attempt] = explode(':', $event['reference']);
        DB::transaction(function () use ($id, $attempt, $event): void {
            $deposit = Deposit::query()->lockForUpdate()->findOrFail($id);
            if ((int) $attempt < $deposit->sweep_attempt) {
                return;
            }
            if ((int) $attempt !== $deposit->sweep_attempt || $deposit->network !== $event['network']
                || $deposit->sweep_destination !== ChainAddress::normalize($deposit->network, $event['address'])) {
                abort(409, '归集回调与原记录不一致。');
            }
            if ($deposit->sweep_status === $event['status'] && $deposit->sweep_transaction_hash === $event['transaction_hash']) {
                return;
            }
            abort_unless($deposit->sweep_status === 'sending', 409, '归集状态已经更新。');
            $deposit->update([
                'sweep_status' => $event['status'],
                'sweep_transaction_hash' => $event['transaction_hash'],
                'sweep_next_attempt_at' => null,
            ]);
        }, 5);
    }

    private function due(Builder $query, string $column): Builder
    {
        return $query->where(fn (Builder $query) => $query->whereNull($column)->orWhere($column, '<=', now()));
    }
}
