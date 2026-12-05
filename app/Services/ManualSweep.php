<?php

namespace App\Services;

use App\Models\Administrator;
use App\Models\Deposit;
use App\Models\PaymentNetwork;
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
        $rows = Deposit::query()->where('network', $network)->where('status', 'credited')
            ->where('sweep_status', 'queued')->whereNull('sweep_batch_id')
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
