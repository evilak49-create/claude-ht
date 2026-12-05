<x-filament-panels::page>
    @php
        $metrics = [
            'registrations' => ['注册', '人', 'heroicon-o-users', 'sky'],
            'rentals' => ['出租', '笔', 'heroicon-o-briefcase', 'teal'],
            'purchases' => ['购买', '笔', 'heroicon-o-shopping-bag', 'violet'],
            'deposits' => ['充值', '', 'heroicon-o-arrow-down-tray', 'teal'],
            'withdrawals' => ['提现', '', 'heroicon-o-arrow-up-tray', 'sky'],
        ];
        $tasks = collect([
            ['待审核出租', 'heroicon-o-briefcase', 'rentals.manage', $summary['pending']['rentals'], fn () => \App\Filament\Resources\RentalApplicationResource::getUrl('index', ['tableFilters' => ['status' => ['value' => 'pending']]])],
            ['待审核提现', 'heroicon-o-banknotes', 'funds.payout', $summary['pending']['withdrawals'], fn () => \App\Filament\Resources\Payments\WithdrawalResource::getUrl('index', ['tableFilters' => ['status' => ['value' => 'review']]])],
        ])->filter(fn ($task) => auth('admin')->user()?->allows($task[2]));
        $links = collect([
            ['会员列表', 'heroicon-o-users', \App\Filament\Resources\MemberResource::class],
            ['出租项目', 'heroicon-o-squares-2x2', \App\Filament\Resources\RentalProjectResource::class],
            ['资金明细', 'heroicon-o-document-chart-bar', \App\Filament\Resources\WalletEntryResource::class],
        ])->filter(fn ($entry) => $entry[2]::canAccess());
        $dashboard = [
            'summary' => \Illuminate\Support\Arr::except($summary, ['pending']),
            'date' => now('Asia/Singapore')->toDateString(),
            'trend' => $trend,
            'tasks' => $tasks->map(fn ($task) => ['label' => $task[0], 'count' => $task[3], 'url' => $task[4]()])->values(),
            'links' => $links->map(fn ($entry) => ['label' => $entry[0], 'url' => $entry[2]::getUrl()])->values(),
        ];
    @endphp
    <div id="admin-pro-dashboard" data-layout="{{ json_encode($dashboard, JSON_THROW_ON_ERROR) }}"></div>
    <div @class(['ops-dashboard-layout', 'ops-dashboard-with-aside' => $tasks->isNotEmpty() || $links->isNotEmpty()])>
        <section class="ops-dashboard-main" aria-labelledby="ops-metrics-heading">
            <div class="ops-section-heading">
                <h2 id="ops-metrics-heading">今日运营</h2>
                <time class="ops-timezone" datetime="{{ now('Asia/Singapore')->toDateString() }}">
                    <x-filament::icon icon="heroicon-o-calendar-days" />
                    {{ now('Asia/Singapore')->format('Y-m-d') }} <span>UTC+8</span>
                </time>
            </div>
            <div class="ops-metrics">
                @foreach ($metrics as $key => [$label, $unit, $icon, $tone])
                    @continue(! array_key_exists($key, $summary))
                    <article @class(['ops-metric', 'ops-metric-money' => ! $unit]) data-tone="{{ $tone }}">
                        <div class="ops-metric-heading">
                            <span class="ops-icon-tile"><x-filament::icon :icon="$icon" /></span>
                            <h3>{{ $label }}</h3>
                        </div>
                        <div class="ops-metric-value">
                            @if (is_array($summary[$key]['today']))
                                @forelse ($summary[$key]['today'] as $token => $cents)
                                    <div>{{ number_format($cents / 100, 2) }} <small>{{ $token }}</small></div>
                                @empty
                                    —
                                @endforelse
                            @else
                                {{ number_format($summary[$key]['today']) }} <small>{{ $unit }}</small>
                            @endif
                        </div>
                        <dl class="ops-metric-history">
                            @foreach (['yesterday' => '昨日', 'total' => '累计'] as $period => $name)
                                <div>
                                    <dt>{{ $name }}</dt>
                                    <dd>
                                        @if (is_array($summary[$key][$period]))
                                            @forelse ($summary[$key][$period] as $token => $cents)
                                                <span class="ops-currency-line">{{ number_format($cents / 100, 2) }} {{ $token }}</span>
                                            @empty
                                                —
                                            @endforelse
                                        @else
                                            {{ number_format($summary[$key][$period]) }} {{ $unit }}
                                        @endif
                                    </dd>
                                </div>
                            @endforeach
                        </dl>
                    </article>
                @endforeach
            </div>
        </section>
        @if ($tasks->isNotEmpty() || $links->isNotEmpty())
            <aside class="ops-dashboard-aside" aria-label="运营入口">
                @if ($tasks->isNotEmpty())
                    <section class="ops-dashboard-panel" aria-labelledby="ops-task-heading">
                        <div class="ops-section-heading"><h2 id="ops-task-heading">待审核</h2></div>
                        <div class="ops-tasks">
                            @foreach ($tasks as [$label, $icon, $ability, $count, $url])
                                <a class="ops-task" href="{{ $url() }}" data-tone="{{ $count ? 'amber' : 'sky' }}">
                                    <span class="ops-icon-tile"><x-filament::icon :icon="$icon" /></span>
                                    <strong>{{ $label }}</strong>
                                    <span class="ops-task-count">{{ $count }}<small> 笔</small></span>
                                    <x-filament::icon icon="heroicon-o-chevron-right" class="ops-task-arrow" />
                                </a>
                            @endforeach
                        </div>
                    </section>
                @endif
                @if ($links->isNotEmpty())
                    <section class="ops-dashboard-panel" aria-labelledby="ops-link-heading">
                        <div class="ops-section-heading"><h2 id="ops-link-heading">快捷入口</h2></div>
                        <div class="ops-dashboard-links">
                            @foreach ($links as [$label, $icon, $resource])
                                <a href="{{ $resource::getUrl() }}" data-tone="sky">
                                    <span class="ops-icon-tile"><x-filament::icon :icon="$icon" /></span>
                                    <span>{{ $label }}</span>
                                    <x-filament::icon icon="heroicon-o-chevron-right" class="ops-task-arrow" />
                                </a>
                            @endforeach
                        </div>
                    </section>
                @endif
            </aside>
        @endif
    </div>
</x-filament-panels::page>
