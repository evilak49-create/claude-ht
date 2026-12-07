@php
    $status = \App\Filament\Resources\Payments\WithdrawalResource::statusLabel($record->status);
    $values = [
        '申请金额' => [$record->total_debit_cents, 'USD'],
        '手续费' => [$record->fee_cents, 'USD'],
        $record->status === 'completed' ? '实际到账' : '预计到账' => [$record->amount_cents, $record->token],
    ];
@endphp
<div class="ops-withdrawal-summary">
    <dl class="ops-review-amounts">
        @foreach ($values as $label => [$cents, $currency])
            <div @class(['ops-net' => $loop->last])>
                <dt>{{ $label }}</dt>
                <dd>{{ number_format($cents / 100, 2) }} <small>{{ $currency }}</small></dd>
            </div>
        @endforeach
    </dl>
    <dl class="ops-review-meta">
        <div><dt>订单状态</dt><dd><x-filament::badge :color="\App\Filament\AdminStatus::color($status)">{{ $status }}</x-filament::badge></dd></div>
        <div><dt>会员</dt><dd>
            <x-admin-member-link :member="$record->user">
                {{ $record->user?->name ?? '—' }} <span>{{ $record->user?->phone }}</span>
            </x-admin-member-link>
        </dd></div>
        <div><dt>币种与网络</dt><dd>{{ $record->token }} / {{ $record->network }}</dd></div>
        <div class="ops-review-address"><dt>订单收款地址</dt><dd><bdi>{{ $record->address }}</bdi></dd></div>
        @if ($record->transaction_hash)
            <div class="ops-review-address"><dt>交易哈希</dt><dd><bdi>{{ $record->transaction_hash }}</bdi></dd></div>
        @endif
        <div><dt>申请时间（UTC+8）</dt><dd>{{ $record->created_at?->timezone('Asia/Singapore')->format('Y-m-d H:i:s') ?? '—' }}</dd></div>
        <div><dt>审核人</dt><dd>{{ $record->reviewer?->name ?? '—' }}</dd></div>
        @if ($record->failure_reason)
            <div class="ops-review-address"><dt>处理说明</dt><dd>{{ $record->failure_reason }}</dd></div>
        @endif
    </dl>
</div>
