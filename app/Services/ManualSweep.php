<?php

namespace App\Services;

use App\Models\Administrator;
use App\Models\Deposit;
use App\Models\PaymentNetwork;
use App\Models\PayoutAccount;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManualSweep
{
    public function __construct(
        private PaymentGateway $gateway,
        private PaymentCustody $custody,
    ) {}

    public function snapshot(string $network, string $token): array
    {
        $rows = Deposit::query()->where('network', $network)->whereIn('status', ['credited', 'below_precision'])
            ->where('sweep_status', 'queued')->whereNull('sweep_batch_id')
            ->whereNotNull('deposit_address_id')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('deposits as active_sweep')
                ->whereColumn('active_sweep.deposit_address_id', 'deposits.deposit_address_id')
                ->whereColumn('active_sweep.deposit_method_id', 'deposits.deposit_method_id')
                ->whereNotNull('active_sweep.sweep_batch_id')->whereIn('active_sweep.sweep_status', ['queued', 'sending', 'waiting_fee', 'failed']))
            ->whereHas('method', fn ($query) => $query->where('token', $token))
            ->with('depositAddress:id,address')->orderBy('id')->get();

        $destination = PaymentNetwork::query()->where('code', $network)->value('sweep_address');

        return [
            'destination' => $destination,
            'ids' => $rows->modelKeys(),
            'addresses' => $rows->pluck('deposit_address_id')->unique()->count(),
            'source_addresses' => $rows->pluck('depositAddress.address')->filter()->unique()->values()->all(),
            'amount' => $this->total($rows),
            'fingerprint' => hash('sha256', json_encode([$destination, $rows->modelKeys(), $rows->pluck('amount')], JSON_THROW_ON_ERROR)),
        ];
    }

    public function total(Collection $deposits): string
    {
        return (string) $deposits->reduce(fn (BigDecimal $total, Deposit $deposit) => $total->plus($deposit->amount), BigDecimal::zero())->strippedOfTrailingZeros();
    }

    public function settledTotal(Collection $deposits): string
    {
        $groups = $deposits->groupBy(fn (Deposit $deposit) => $deposit->sweep_leader_id ?? $deposit->id);

        return (string) $groups->reduce(function (BigDecimal $total, Collection $group): BigDecimal {
            $actual = $group->first(fn (Deposit $deposit) => $deposit->sweep_actual_amount !== null)?->sweep_actual_amount;

            return $total->plus($actual ?? $this->total($group));
        }, BigDecimal::zero())->strippedOfTrailingZeros();
    }

    public function feeAccount(string $network, string $token): ?PayoutAccount
    {
        return PayoutAccount::query()->where(['network' => $network, 'token' => $token, 'enabled' => true,
            'is_default' => true, 'uses_split_key' => true])->first();
    }

    public function reserveFunded(Administrator $actor, string $network, string $token, string $fingerprint, int $accountId, string $feeAddress): int
    {
        abort_unless($actor->allows('funds.sweep'), 403);

        return DB::transaction(function () use ($actor, $network, $token, $fingerprint, $accountId, $feeAddress): int {
            PaymentNetwork::query()->whereKey($network)->lockForUpdate()->firstOrFail();
            $account = $this->feeAccount($network, $token);
            $current = $this->snapshot($network, $token);
            if ($account?->id !== $accountId || $account->address !== $feeAddress || ! $this->custody->available()
                || ! ChainAddress::normalize($network, $current['destination'] ?? '') || $current['ids'] === []
                || ! hash_equals($current['fingerprint'], $fingerprint)) {
                throw ValidationException::withMessages(['keySuffix' => '归集明细或付款账户已变更，或签名服务未就绪。请重新打开详情。']);
            }

            $batch = DB::table('sweep_batches')->insertGetId([
                'network' => $network, 'token' => $token, 'destination' => $current['destination'],
                'fee_account_id' => $accountId, 'fee_address' => $feeAddress,
                'administrator_id' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $groups = Deposit::query()->whereKey($current['ids'])->orderBy('id')->get()->groupBy(
                fn (Deposit $deposit) => $deposit->deposit_address_id.':'.$deposit->deposit_method_id,
            );
            foreach ($groups as $group) {
                $updated = Deposit::query()->whereKey($group->modelKeys())->whereNull('sweep_batch_id')->where('sweep_status', 'queued')->update([
                    'sweep_batch_id' => $batch, 'sweep_destination' => $current['destination'], 'sweep_signer' => 'custody',
                    'sweep_leader_id' => $group->first()->id,
                ]);
                abort_unless($updated === $group->count(), 409);
            }

            return $batch;
        }, 3);
    }

    public function authorizeFunded(Administrator $actor, int $id, #[\SensitiveParameter] string $keySuffix): void
    {
        abort_unless($actor->allows('funds.sweep'), 403);
        $batch = DB::table('sweep_batches')->whereNotNull('fee_account_id')->where('administrator_id', $actor->id)->find($id);
        abort_unless($batch, 404);
        $account = $this->feeAccount($batch->network, $batch->token);
        if ($account?->id !== $batch->fee_account_id || $account->address !== $batch->fee_address) {
            throw ValidationException::withMessages(['keySuffix' => '默认付款账户已变更，当前批次无法授权。']);
        }
        $this->custody->authorizeSweep($id, [
            'network' => $batch->network, 'token' => $batch->token, 'address' => $batch->destination,
            'source_address' => $batch->fee_address,
        ], $keySuffix);
        DB::table('sweep_batches')->where('id', $id)->update(['fee_authorized_at' => now(), 'updated_at' => now()]);
    }

    public function submit(Administrator $actor, string $network, string $token, string $fingerprint, string $totp): int
    {
        abort_unless($actor->allows('funds.sweep'), 403);
        $useCustody = $this->custody->configured();
        $signer = $useCustody ? $this->custody : $this->gateway;
        if (! $signer->available()) {
            throw ValidationException::withMessages(['totp' => '签名服务未就绪，归集尚未发起。']);
        }

        return DB::transaction(function () use ($actor, $network, $token, $fingerprint, $totp, $useCustody): int {
            PaymentNetwork::query()->where('code', $network)->lockForUpdate()->firstOrFail();
            $current = $this->snapshot($network, $token);
            if (! $current['destination'] || ! ChainAddress::normalize($network, $current['destination'])
                || $current['ids'] === [] || ! hash_equals($current['fingerprint'], $fingerprint)) {
                throw ValidationException::withMessages(['totp' => '归集明细已变更或未配置有效目标地址，请重新生成预览。']);
            }
            if (! $useCustody && Deposit::query()->whereKey($current['ids'])
                ->whereHas('depositAddress', fn ($query) => $query->whereNotNull('custody_key_reference'))->exists()) {
                throw ValidationException::withMessages(['totp' => '该批次包含自有托管地址，请先恢复自有签名服务。']);
            }
            if (! $actor->consumeTotp($totp)) {
                throw ValidationException::withMessages(['totp' => '验证码无效或已使用。']);
            }
            $batch = DB::table('sweep_batches')->insertGetId([
                'network' => $network, 'token' => $token, 'destination' => $current['destination'],
                'administrator_id' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $updated = Deposit::query()->whereKey($current['ids'])->whereNull('sweep_batch_id')->where('sweep_status', 'queued')
                ->update([
                    'sweep_batch_id' => $batch,
                    'sweep_destination' => $current['destination'],
                    'sweep_signer' => $useCustody ? 'custody' : 'gateway',
                ]);
            abort_unless($updated === count($current['ids']), 409);

            return $batch;
        }, 3);
    }
}
