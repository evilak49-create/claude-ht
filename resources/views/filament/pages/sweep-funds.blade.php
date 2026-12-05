<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">归集概览</x-slot>
        <div style="overflow:auto">
            <table style="width:100%;text-align:left">
                <thead><tr><th>币种／网络</th><th>累计链上收款</th><th>待归集</th><th>待补手续费</th><th>归集中</th><th>已归集</th><th>失败笔数</th><th>操作</th></tr></thead>
                <tbody>
                @foreach ($overview as $row)
                    <tr>
                        <td>{{ $row['token'] }} / {{ $row['network'] }}</td><td>{{ $row['received'] }}</td><td>{{ $row['queued'] }}</td><td>{{ $row['waiting_fee'] }}</td><td>{{ $row['sending'] }}</td><td>{{ $row['completed'] }}</td><td>{{ $row['failed'] }}</td>
                        <td><x-filament::button size="sm" wire:click="prepare('{{ $row['network'] }}', '{{ $row['token'] }}')">发起归集</x-filament::button></td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </x-filament::section>
    @if ($preview)
        <x-filament::section>
            <x-slot name="heading">确认归集</x-slot>
            <form wire:submit="queue" style="display:grid;gap:.75rem">
                <p>请先由平台向来源地址手工转入手续费。TRC20 使用 TRX，BEP20 使用 BNB。余额不足时，原批次将等待补足。</p>
                <p>目标地址 {{ $preview['destination'] ?? '未配置' }}</p>
                <p>{{ $preview['addresses'] }} 个地址，预计归集 {{ $preview['amount'] }} {{ $token }}</p>
                @if ($preview['source_addresses'])
                    <details>
                        <summary>查看待补手续费的来源地址</summary>
                        <ul style="overflow-wrap:anywhere">
                            @foreach ($preview['source_addresses'] as $address)
                                <li>{{ $address }}</li>
                            @endforeach
                        </ul>
                    </details>
                @endif
                <label>验证器验证码 <x-filament::input.wrapper><x-filament::input wire:model="totp" inputmode="numeric" maxlength="6" autocomplete="one-time-code" /></x-filament::input.wrapper></label>
                @error('totp')<p role="alert">{{ $message }}</p>@enderror
                <x-filament::button type="submit" :disabled="! $preview['destination'] || $preview['ids'] === []">确认归集</x-filament::button>
            </form>
        </x-filament::section>
    @endif
    <x-filament::section>
        <x-slot name="heading">归集记录</x-slot>
        <p><x-filament::link :href="\App\Filament\Resources\Payments\DepositAddressResource::getUrl()">查看收款地址</x-filament::link></p>
        <ul>
        @forelse ($batches as $batch)
            <li><x-filament::link :href="\App\Filament\Resources\Payments\DepositResource::getUrl('index', ['tableFilters' => ['batch' => ['value' => $batch->id]]])">#{{ $batch->id }} · {{ $batch->token }} / {{ $batch->network }} · {{ $batch->created_at }}</x-filament::link></li>
        @empty
            <li>暂无归集批次</li>
        @endforelse
        </ul>
    </x-filament::section>
</x-filament-panels::page>
