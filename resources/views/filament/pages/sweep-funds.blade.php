<x-filament-panels::page>
    <div class="ops-sweep">
        <x-filament::section>
            <x-slot name="heading">归集概览</x-slot>
            <div class="ops-sweep-networks">
                @forelse ($overview as $row)
                    <article class="ops-sweep-network" wire:key="sweep-network-{{ $row['network'] }}-{{ $row['token'] }}">
                        <header class="ops-sweep-toolbar">
                            <h3>{{ $row['token'] }} <span class="ops-sweep-badge">{{ $row['network'] }}</span></h3>
                            <x-filament::button size="sm"
                                wire:click="prepare('{{ $row['network'] }}', '{{ $row['token'] }}')"
                                wire:loading.attr="disabled" wire:target="prepare,queue">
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

        @if ($preview)
            <div wire:key="sweep-preview-{{ $network }}-{{ $token }}" x-data
                x-init="$nextTick(() => $el.querySelector('[data-sweep-preview-heading]')?.focus())">
                <x-filament::section>
                    <x-slot name="heading"><span data-sweep-preview-heading tabindex="-1">确认归集</span></x-slot>
                    <x-slot name="afterHeader"><span class="ops-sweep-badge">{{ $token }} / {{ $network }}</span></x-slot>
                    <form wire:submit="queue" class="ops-sweep-confirm">
                        <dl class="ops-sweep-preview">
                            <div><dt>预计归集</dt><dd><bdi>{{ $preview['amount'] }}</bdi> <small>{{ $token }}</small></dd></div>
                            <div><dt>来源地址数</dt><dd>{{ $preview['addresses'] }} <small>个</small></dd></div>
                            <div class="ops-sweep-destination"><dt>目标地址</dt><dd><bdi>{{ $preview['destination'] ?? '未配置' }}</bdi></dd></div>
                        </dl>
                        @if ($preview['ids'] === [])
                            <p class="ops-sweep-note">当前渠道没有可以发起归集的记录。</p>
                        @else
                            <p class="ops-sweep-note">请先手工向来源地址转入 {{ $network === 'TRC20' ? 'TRX' : 'BNB' }} 作为手续费。手续费不足时，原批次将等待补足。</p>
                        @endif
                        @if ($preview['source_addresses'])
                            <details class="ops-sweep-addresses">
                                <summary>查看来源地址（{{ count($preview['source_addresses']) }}）</summary>
                                <ul>
                                    @foreach ($preview['source_addresses'] as $address)
                                        <li><bdi>{{ $address }}</bdi></li>
                                    @endforeach
                                </ul>
                            </details>
                        @endif
                        <div class="ops-sweep-verification">
                            <label for="sweep-totp">验证器验证码</label>
                            <x-filament::input.wrapper :valid="! $errors->has('totp')">
                                <x-filament::input id="sweep-totp" wire:model="totp" inputmode="numeric" maxlength="6"
                                    autocomplete="one-time-code" placeholder="6 位验证码"
                                    :disabled="! $preview['destination'] || $preview['ids'] === []"
                                    :aria-describedby="$errors->has('totp') ? 'sweep-totp-error' : null" />
                            </x-filament::input.wrapper>
                            @error('totp')<p id="sweep-totp-error" class="ops-sweep-error" role="alert">{{ $message }}</p>@enderror
                        </div>
                        <div class="ops-sweep-actions">
                            <x-filament::button type="button" color="gray" wire:click="cancelPreview"
                                wire:loading.attr="disabled" wire:target="queue">取消</x-filament::button>
                            <x-filament::button type="submit" :disabled="! $preview['destination'] || $preview['ids'] === []"
                                wire:loading.attr="disabled" wire:target="queue">确认归集</x-filament::button>
                        </div>
                    </form>
                </x-filament::section>
            </div>
        @endif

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
                                        <td><x-filament::link :href="\App\Filament\Resources\Payments\DepositResource::getUrl('index', ['tableFilters' => ['batch' => ['value' => $batch->id]]])"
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
