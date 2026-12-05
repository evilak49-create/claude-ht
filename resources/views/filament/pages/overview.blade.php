<x-filament-panels::page>
    @php
        $metrics = [
            'registrations' => ['注册', '人'],
            'rentals' => ['出租', '笔'],
            'purchases' => ['购买', '笔'],
            'deposits' => ['充值', ''],
            'withdrawals' => ['提现', ''],
        ];
        $display = static fn ($value, $unit) => is_array($value)
            ? (collect($value)->map(fn ($cents, $token) => number_format($cents / 100, 2).' '.$token)->implode(' / ') ?: '—')
            : number_format($value).' '.$unit;
    @endphp
    <div style="display:grid;gap:1rem;grid-template-columns:repeat(auto-fit,minmax(min(100%, 12rem),1fr))">
        @foreach ($metrics as $key => [$label, $unit])
            @continue(! array_key_exists($key, $summary))
            <x-filament::section>
                <x-slot name="heading">{{ $label }}</x-slot>
                <dl>
                    <dt class="fi-color-gray">今日</dt>
                    <dd style="font-size:1.5rem;font-weight:650;overflow-wrap:anywhere">{{ $display($summary[$key]['today'], $unit) }}</dd>
                    <dt style="margin-top:.75rem">昨日</dt>
                    <dd>{{ $display($summary[$key]['yesterday'], $unit) }}</dd>
                    <dt style="margin-top:.5rem">累计</dt>
                    <dd>{{ $display($summary[$key]['total'], $unit) }}</dd>
                </dl>
            </x-filament::section>
        @endforeach
    </div>
    <x-filament::section>
        <x-slot name="heading">待审核</x-slot>
        <div style="display:flex;gap:1rem;flex-wrap:wrap">
            @if (auth('admin')->user()?->allows('rentals.manage'))
                <x-filament::button tag="a" color="{{ $summary['pending']['rentals'] ? 'warning' : 'gray' }}" href="{{ \App\Filament\Resources\RentalApplicationResource::getUrl('index', ['tableFilters' => ['status' => ['value' => 'pending']]]) }}">
                    出租 {{ $summary['pending']['rentals'] }} 笔
                </x-filament::button>
            @endif
            @if (auth('admin')->user()?->allows('funds.payout'))
                <x-filament::button tag="a" color="{{ $summary['pending']['withdrawals'] ? 'warning' : 'gray' }}" href="{{ \App\Filament\Resources\Payments\WithdrawalResource::getUrl('index', ['tableFilters' => ['status' => ['value' => 'review']]]) }}">
                    提现 {{ $summary['pending']['withdrawals'] }} 笔
                </x-filament::button>
            @endif
        </div>
    </x-filament::section>
</x-filament-panels::page>
