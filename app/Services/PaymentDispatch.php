<?php

namespace App\Services;

use App\Models\Deposit;
use App\Models\Withdrawal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PaymentDispatch
{
    public function __construct(
        private PaymentGateway $gateway,
        private PaymentCustody $custody,
    ) {}

    public function run(): void
    {
        Withdrawal::query()->where('status', 'transfer')->where('next_attempt_at', '<=', now())->update(['status' => 'verify']);
        if ($this->gateway->available()) {
            $this->dispatchWithdrawals();
        }

        $this->dispatchSweeps();
    }

    private function dispatchWithdrawals(): void
    {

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
    }

    private function dispatchSweeps(): void
    {
        $signers = array_keys(array_filter([
            'gateway' => $this->gateway->available(),
            'custody' => $this->custody->available(),
        ]));
        if ($signers === []) {
            return;
        }

        $preferred = $this->custody->configured() ? 'custody' : 'gateway';
        $deposits = Deposit::query()->whereIn('sweep_status', ['queued', 'sending', 'waiting_fee'])
            ->whereNotNull('sweep_batch_id')->whereNotNull('sweep_destination')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('sweep_batches')
                ->whereColumn('sweep_batches.id', 'deposits.sweep_batch_id')->whereNotNull('fee_account_id')->whereNull('fee_authorized_at'))
            ->where(function (Builder $query) use ($signers, $preferred): void {
                $query->whereIn('sweep_signer', $signers);
                if (in_array($preferred, $signers, true)) {
                    $query->orWhere(fn (Builder $unsent) => $unsent->whereNull('sweep_signer')
                        ->when($preferred === 'gateway', fn (Builder $query) => $query
                            ->whereHas('depositAddress', fn (Builder $address) => $address->whereNull('custody_key_reference'))));
                }
            });
        $this->due(clone $deposits, 'sweep_next_attempt_at')->oldest('id')->limit(15)->get()
            ->each(function (Deposit $deposit) use ($deposits, $preferred): void {
                $signer = $deposit->sweep_signer ?? $preferred;
                $candidate = (clone $deposits)->whereKey($deposit->id)
                    ->where('sweep_signer', $deposit->sweep_signer)->where('sweep_attempt', $deposit->sweep_attempt);
                $claimed = $this->due($candidate, 'sweep_next_attempt_at')->update([
                    'sweep_signer' => $signer,
                    'sweep_status' => 'sending',
                    'sweep_next_attempt_at' => now()->addMinutes(5),
                ]);
                if ($claimed === 0) {
                    return;
                }
                try {
                    $source = $deposit->depositAddress;
                    $reference = "sweep:{$deposit->id}:{$deposit->sweep_attempt}";
                    $transfer = [
                        'token' => $deposit->method->token,
                        'network' => $deposit->network,
                        'contract' => $deposit->method->contract,
                        'address' => $deposit->sweep_destination,
                        'source_address' => $source->address,
                        'source_transaction_hash' => $deposit->transaction_hash,
                        'source_transfer_index' => $deposit->transfer_index,
                        'amount' => $deposit->amount,
                    ];
                    if ($signer === 'custody') {
                        if (DB::table('sweep_batches')->where('id', $deposit->sweep_batch_id)->whereNotNull('fee_account_id')->exists()) {
                            $transfer['funding_batch'] = 'sweep-batch:'.$deposit->sweep_batch_id;
                        }
                        if ($this->custody->sweep($reference, $source, $transfer)) {
                            Deposit::query()->whereKey($deposit->id)->where('sweep_attempt', $deposit->sweep_attempt)
                                ->where('sweep_status', 'sending')->update(['sweep_status' => 'waiting_fee']);
                        }
                    } else {
                        $this->gateway->sweep($reference, $transfer);
                    }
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
            abort_unless(in_array($deposit->sweep_status, ['sending', 'waiting_fee'], true), 409, '归集状态已经更新。');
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
