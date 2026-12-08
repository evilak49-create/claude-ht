<x-filament-panels::page>
    <style>
        .rental-progress-grid { display: grid; grid-template-columns: repeat(10, minmax(0, 1fr)); gap: .6rem; }
        .rental-progress-day { display: grid; place-content: center; min-height: 3.15rem; border: 1px solid #dbe1ea; border-radius: .65rem; font-weight: 600; font-variant-numeric: tabular-nums; cursor: pointer; }
        .rental-progress-day[data-status='paid'] { color: #166534; background: #dcfce7; border-color: #bbf7d0; }
        .rental-progress-day[data-status='paused'] { color: #334155; background: #cbd5e1; border-color: #94a3b8; }
        .rental-progress-day[data-status='ended'] { color: #64748b; border-style: dashed; }
        .dark .rental-progress-day { border-color: #475569; }
        .dark .rental-progress-day[data-status='paid'] { color: #bbf7d0; background: #14532d; border-color: #15803d; }
        .dark .rental-progress-day[data-status='paused'] { color: #f1f5f9; background: #475569; border-color: #64748b; }
        .dark .rental-progress-day[data-status='ended'] { color: #94a3b8; }
        .rental-progress-day:focus-visible, .rental-progress-day[aria-pressed='true'] { outline: 2px solid currentColor; outline-offset: 2px; }
        .rental-progress-summary, .rental-progress-detail { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: .8rem; }
        .rental-progress-summary dt, .rental-progress-detail dt { font-size: .8rem; color: #64748b; }
        .dark .rental-progress-summary dt, .dark .rental-progress-detail dt { color: #94a3b8; }
        .rental-progress-summary dd { font-weight: 600; font-size: 1.08rem; }
        .rental-progress-detail dd { font-weight: 600; overflow-wrap: anywhere; }
        .rental-progress-legend { display: flex; flex-wrap: wrap; gap: .5rem; margin-block: 1rem; }
        .rental-progress-legend span { padding: .22rem .5rem; font-size: .8rem; border-radius: .4rem; }
        .rental-progress-legend span[data-status='paid'] { color: #166534; background: #dcfce7; }
        .rental-progress-legend span[data-status='paused'] { color: #334155; background: #cbd5e1; }
        .rental-progress-legend span[data-status='scheduled'] { border: 1px solid #94a3b8; }
        .rental-progress-selected { border-top: 1px solid #94a3b866; padding-top: 1rem; margin-top: 1.2rem; }
        .rental-progress-selected h3 { margin-bottom: .7rem; font-weight: 600; }
        @media (max-width: 850px) { .rental-progress-grid { grid-template-columns: repeat(6, minmax(0, 1fr)); } }
        @media (max-width: 540px) {
            .rental-progress-grid { grid-template-columns: repeat(5, minmax(0, 1fr)); }
            .rental-progress-summary, .rental-progress-detail { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
    </style>

    <x-filament::section>
        <x-slot name="heading">每日佣金</x-slot>
        <x-slot name="description">
            {{ $application->commission_paused_at ? '佣金已暂停' : \App\Models\RentalApplication::STATUSES[$application->status] }} · 新加坡时间每日 12:00 结算
        </x-slot>

        <dl class="rental-progress-summary">
            <div><dt>周期进度</dt><dd>{{ $application->processedPayoutDays() }} / {{ $application->days }} 天</dd></div>
            <div><dt>已发放</dt><dd>{{ $application->paid_days }} 天</dd></div>
            <div><dt>暂停未发放</dt><dd>{{ count($application->skipped_payout_days ?? []) }} 天</dd></div>
            <div><dt>累计到账</dt><dd>USD {{ number_format($application->received_cents / 100, 2) }}</dd></div>
        </dl>

        @if ($initialDay)
            <div x-data="{ day: @js($initialDay) }" wire:key="rental-days-{{ $application->processedPayoutDays() }}">
                <div class="rental-progress-legend" aria-label="状态图例">
                    <span data-status="paid">已发放</span>
                    <span data-status="paused">暂停未发放</span>
                    <span data-status="scheduled">待发放</span>
                </div>
                <div class="rental-progress-grid" aria-label="每日进度">
                    @foreach ($days as $entry)
                        <button type="button" class="rental-progress-day" data-status="{{ $entry['status'] }}"
                            aria-label="第 {{ $entry['number'] }} 天，{{ $entry['label'] }}"
                            :aria-pressed="day.number === {{ $entry['number'] }}"
                            x-on:click="day = @js($entry)">{{ str_pad($entry['number'], 2, '0', STR_PAD_LEFT) }}</button>
                    @endforeach
                </div>

                <div class="rental-progress-selected" aria-live="polite">
                    <h3>第 <span x-text="day.number"></span> 天</h3>
                    <dl class="rental-progress-detail">
                        <div><dt>状态</dt><dd x-text="day.label"></dd></div>
                        <div><dt>计划结算</dt><dd x-text="day.scheduled ?? '—'"></dd></div>
                        <div><dt>实际到账</dt><dd x-text="day.credited ?? '—'"></dd></div>
                        <div><dt>发放金额</dt><dd x-text="day.amount"></dd></div>
                    </dl>
                </div>
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>
