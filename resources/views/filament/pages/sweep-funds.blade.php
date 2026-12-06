<x-filament-panels::page>
    <div class="ops-sweep">
        <x-filament::section>
            <x-slot name="heading">归集概览</x-slot>
            <div class="ops-sweep-networks">
                @forelse ($overview as $row)
                    <article class="ops-sweep-network" wire:key="sweep-network-{{ $row['network'] }}-{{ $row['token'] }}">
                        <header class="ops-sweep-toolbar">
                            <h3>{{ $row['token'] }} <span class="ops-sweep-badge">{{ $row['network'] }}</span></h3>
                            <x-filament::button size="sm" tag="a"
                                :href="\App\Filament\Pages\SweepDetails::getUrl(['network' => $row['network'], 'token' => $row['token']])">
                                发起归集
                            </x-filament::button>
                        </header>
                        <dl class="ops-sweep-totals">
                            <div class="ops-sweep-primary"><dt>待归集</dt><dd><bdi>{{ $row['queued'] }}</bdi> <small>{{ $row['token'] }}</small></dd></div>
                            <div><dt>累计链上收款</dt><dd><bdi>{{ $row['received'] }}</bdi> <small>{{ $row['token'] }}</small></dd></div>
                            <div><dt>待补手续费</dt><dd><bdi>{{ $row['waiting_fee'] }}</bdi> <small>{{ $row['token'] }}</small></dd></div>
                            <div><dt>归集中</dt><dd><bdi>{{ $row['sending'] }}</bdi> <small>{{ $row['token'] }}</small></dd></div>
                            <div><dt>已归集</dt><dd><bdi>{{ $row['completed'] }}</bdi> <small>{{ $row['token'] }}</small></dd></div>
                            <div><dt>失败笔数</dt><dd>{{ $row['failed'] }} <small>笔</small></dd></div>
                        </dl>
                    </article>
                @empty
                    <p class="ops-sweep-empty">暂无收款渠道</p>
                @endforelse
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">归集记录</x-slot>
            <div class="ops-sweep-records">
                <div class="ops-sweep-toolbar ops-sweep-record-toolbar">
                    <x-filament::link :href="\App\Filament\Resources\Payments\DepositAddressResource::getUrl()">查看收款地址</x-filament::link>
                    <details class="ops-sweep-filters" @if ($errors->has('batchFrom') || $errors->has('batchUntil')) open @endif>
                        <summary>筛选</summary>
                        <form wire:submit="filterBatches" class="ops-sweep-date-form">
                            <div>
                                <label for="sweep-date-from">开始日期（UTC+8）</label>
                                <x-filament::input.wrapper :valid="! $errors->has('batchFrom')">
                                    <x-filament::input id="sweep-date-from" type="date" wire:model="batchFrom" />
                                </x-filament::input.wrapper>
                                @error('batchFrom')<p class="ops-sweep-error" role="alert">{{ $message }}</p>@enderror
                            </div>
                            <div>
                                <label for="sweep-date-until">结束日期（UTC+8）</label>
                                <x-filament::input.wrapper :valid="! $errors->has('batchUntil')">
                                    <x-filament::input id="sweep-date-until" type="date" wire:model="batchUntil" />
                                </x-filament::input.wrapper>
                                @error('batchUntil')<p class="ops-sweep-error" role="alert">{{ $message }}</p>@enderror
                            </div>
                            <div class="ops-sweep-actions">
                                <x-filament::button type="button" color="gray" size="sm" wire:click="resetBatchFilters">重置</x-filament::button>
                                <x-filament::button type="submit" size="sm">应用筛选</x-filament::button>
                            </div>
                        </form>
                    </details>
                </div>
                @if (! empty($batchDates['from']) || ! empty($batchDates['until']))
                    <div class="ops-sweep-applied">
                        <p class="ops-sweep-badge">归集日期（UTC+8） {{ $batchDates['from'] ?? '不限' }} 至 {{ $batchDates['until'] ?? '不限' }}</p>
                        <x-filament::button size="sm" color="gray" type="button" wire:click="resetBatchFilters">清除筛选</x-filament::button>
                    </div>
                @endif
                @if ($batches->isNotEmpty())
                    <div class="ops-sweep-table-wrap" role="region" aria-label="归集批次列表" tabindex="0">
                        <table class="ops-sweep-table">
                            <thead><tr><th scope="col">批次编号</th><th scope="col">币种／网络</th><th scope="col">发起时间（UTC+8）</th><th scope="col">操作</th></tr></thead>
                            <tbody>
                                @foreach ($batches as $batch)
                                    @php($createdAt = \Carbon\CarbonImmutable::parse($batch->created_at, 'UTC')->timezone(\App\Services\BusinessCalendar::TIMEZONE))
                                    <tr wire:key="sweep-batch-{{ $batch->id }}">
                                        <th scope="row">#{{ $batch->id }}</th>
                                        <td>{{ $batch->token }} <span class="ops-sweep-badge">{{ $batch->network }}</span></td>
                                        <td><time datetime="{{ $createdAt->toIso8601String() }}">{{ $createdAt->format('Y-m-d H:i:s') }}</time></td>
                                        <td><x-filament::link :href="\App\Filament\Pages\SweepDetails::getUrl(['network' => $batch->network, 'token' => $batch->token, 'batch' => $batch->id])"
                                            :aria-label="'查看批次 #'.$batch->id.' 明细'">查看明细</x-filament::link></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if ($batches->hasPages())
                        <x-filament::pagination :paginator="$batches" />
                    @endif
                @else
                    <p class="ops-sweep-empty">{{ array_filter($batchDates) ? '所选日期内暂无归集批次' : '暂无归集批次' }}</p>
                @endif
            </div>
        </x-filament::section>
    </div>
</x-filament-panels::page>
