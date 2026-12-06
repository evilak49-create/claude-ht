@php
    $providers = ['facebook' => 'Facebook', 'tiktok' => 'TikTok', 'gtm' => 'GTM'];
    $names = ['channel_visit' => '推广访问', 'registration_complete' => '注册成功', 'first_rental' => '首次出租'];
    $states = ['pending' => '待发送', 'sending' => '发送中', 'failed' => '失败', 'browser' => '等待浏览器', 'delivered' => '已发送'];
    $failures = ['connection_failed' => '连接失败', 'event_not_accepted' => '平台未接收', 'destination_unavailable' => '渠道配置已更改或不可用', 'expired' => '事件已过期', 'retry_limit' => '已达到重试上限'];
@endphp

<x-admin-records icon="heroicon-o-signal" :context="$channel->name" :summary="$events->isEmpty() ? '0 条回传记录' : '最近 '.$events->count().' 条回传记录'"
    :records="$events" empty="该渠道暂无回传记录">
    <x-slot:listCaption>事件时间（UTC+8）</x-slot:listCaption>

    @foreach ($events as $event)
        @php
            $status = $states[$event->state] ?? '—';
            $error = $failures[$event->last_error] ?? (preg_match('/\Ahttp_([0-9]{3})\z/', $event->last_error ?? '', $match) ? 'HTTP '.$match[1] : ($event->last_error ? '其他错误' : ''));
        @endphp
        <li class="admin-records-row">
            <header class="admin-records-row-header">
                <div class="admin-records-member">
                    <div>
                        <strong>{{ $names[$event->event] ?? '—' }}</strong>
                        <span>{{ $providers[$event->provider] ?? '—' }}</span>
                    </div>
                </div>
                <x-filament::badge :color="\App\Filament\AdminStatus::color($status)">{{ $status }}</x-filament::badge>
            </header>
            <dl class="admin-records-fields admin-records-event-fields">
                <div><dt>发生时间</dt><dd><x-admin-record-time :value="$event->occurred_at" /></dd></div>
                <div><dt>发送时间</dt><dd><x-admin-record-time :value="$event->delivered_at" /></dd></div>
                <div><dt>尝试次数</dt><dd>{{ (int) $event->attempts }}</dd></div>
                @if ($error)
                    <div class="admin-records-event-error"><dt>最近错误</dt><dd>{{ $error }}</dd></div>
                @endif
            </dl>
        </li>
    @endforeach
</x-admin-records>
