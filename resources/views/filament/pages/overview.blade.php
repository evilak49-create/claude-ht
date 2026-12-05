<x-filament-panels::page>
    @php
        $metrics = [
            'registrations' => ['注册', '人', 'heroicon-o-users', 'sky'],
            'rentals' => ['出租', '笔', 'heroicon-o-briefcase', 'teal'],
            'purchases' => ['购买', '笔', 'heroicon-o-shopping-bag', 'violet'],
            'deposits' => ['充值', '', 'heroicon-o-arrow-down-tray', 'teal'],
            'withdrawals' => ['提现', '', 'heroicon-o-arrow-up-tray', 'amber'],
        ];
        $display = static fn ($value, $unit) => is_array($value)
            ? (collect($value)->map(fn ($cents, $token) => number_format($cents / 100, 2).' '.$token)->implode(' / ') ?: '—')
            : number_format($value).' '.$unit;
        $tasks = [
            ['待审核出租', 'heroicon-o-briefcase', 'rentals.manage', $summary['pending']['rentals'], fn () => \App\Filament\Resources\RentalApplicationResource::getUrl('index', ['tableFilters' => ['status' => ['value' => 'pending']]])],
            ['待审核提现', 'heroicon-o-banknotes', 'funds.payout', $summary['pending']['withdrawals'], fn () => \App\Filament\Resources\Payments\WithdrawalResource::getUrl('index', ['tableFilters' => ['status' => ['value' => 'review']]])],
        ];
        $tasks = collect($tasks)->filter(fn ($task) => auth('admin')->user()?->allows($task[2]));
    @endphp
    <section aria-label="业务统计">
        <div class="ops-section-heading">
            <h2>今日运营</h2>
            <time class="ops-timezone" datetime="{{ now('Asia/Singapore')->toDateString() }}">
                <x-filament::icon icon="heroicon-o-calendar-days" />
                {{ now('Asia/Singapore')->format('Y-m-d') }} <span>UTC+8</span>
            </time>
        </div>
        <div class="ops-metrics">
            @foreach ($metrics as $key => [$label, $unit, $icon, $tone])
                @continue(! array_key_exists($key, $summary))
                <article class="ops-metric" data-tone="{{ $tone }}">
                    <div class="ops-metric-heading">
                        <span class="ops-icon-tile"><x-filament::icon :icon="$icon" /></span>
                        <h3>{{ $label }}</h3>
                    </div>
                    <div class="ops-metric-value">
                        @if (is_array($summary[$key]['today']) && $summary[$key]['today'])
                            @foreach ($summary[$key]['today'] as $token => $cents)
                                <div>{{ number_format($cents / 100, 2) }} <small>{{ $token }}</small></div>
                            @endforeach
                        @elseif (is_array($summary[$key]['today']))
                            —
                        @else
                            {{ number_format($summary[$key]['today']) }} <small>{{ $unit }}</small>
                        @endif
                    </div>
                    <dl class="ops-metric-history">
                        @foreach (['yesterday' => '昨日', 'total' => '累计'] as $period => $name)
                            <div><dt>{{ $name }}</dt><dd>{{ $display($summary[$key][$period], $unit) }}</dd></div>
                        @endforeach
                    </dl>
                </article>
            @endforeach
        </div>
    </section>
    @if ($tasks->isNotEmpty())
        <section aria-labelledby="ops-task-heading">
            <div class="ops-section-heading"><h2 id="ops-task-heading">待审核</h2></div>
            <div class="ops-tasks">
                @foreach ($tasks as [$label, $icon, $ability, $count, $url])
                    <a class="ops-task" href="{{ $url() }}" data-tone="{{ $count ? 'amber' : 'teal' }}">
                        <span class="ops-icon-tile"><x-filament::icon :icon="$icon" /></span>
                        <strong>{{ $label }}</strong>
                        <span class="ops-task-count">{{ $count }}<small> 笔</small></span>
                        <x-filament::icon icon="heroicon-o-chevron-right" class="ops-task-arrow" />
                    </a>
                @endforeach
            </div>
        </section>
    @endif
</x-filament-panels::page>