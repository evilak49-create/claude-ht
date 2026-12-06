@php
    $providers = ['facebook' => 'Facebook', 'tiktok' => 'TikTok', 'gtm' => 'GTM'];
    $names = ['channel_visit' => '推广访问', 'registration_complete' => '注册成功', 'first_rental' => '首次出租'];
    $states = ['pending' => '待发送', 'sending' => '发送中', 'failed' => '失败', 'browser' => '等待浏览器', 'delivered' => '已发送'];
    $failures = ['connection_failed' => '连接失败', 'event_not_accepted' => '平台未接收', 'destination_unavailable' => '渠道配置已更改或不可用', 'expired' => '事件已过期', 'retry_limit' => '已达到重试上限'];
    $eventTime = static fn ($value) => $value ? \Carbon\CarbonImmutable::parse($value, 'UTC')->setTimezone('Asia/Singapore')->format('Y-m-d H:i:s') : '—';
@endphp

@if ($events->isEmpty())
    <p>暂无回传记录。</p>
@else
    <div class="overflow-x-auto">
        <table class="w-full text-sm">
            <thead>
                <tr class="text-start">
                    <th class="p-2 text-start">服务商</th>
                    <th class="p-2 text-start">事件</th>
                    <th class="p-2 text-start">状态</th>
                    <th class="p-2 text-start">尝试次数</th>
                    <th class="p-2 text-start">最近错误</th>
                    <th class="p-2 text-start">发生时间（新加坡）</th>
                    <th class="p-2 text-start">发送时间（新加坡）</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($events as $event)
                    <tr>
                        <td class="p-2">{{ $providers[$event->provider] ?? '—' }}</td>
                        <td class="p-2">{{ $names[$event->event] ?? '—' }}</td>
                        <td class="p-2"><x-filament::badge :color="\App\Filament\AdminStatus::color($states[$event->state] ?? null)">{{ $states[$event->state] ?? '—' }}</x-filament::badge></td>
                        <td class="p-2">{{ (int) $event->attempts }}</td>
                        <td class="p-2">{{ $failures[$event->last_error] ?? (preg_match('/\Ahttp_([0-9]{3})\z/', $event->last_error ?? '', $match) ? 'HTTP '.$match[1] : ($event->last_error ? '其他错误' : '—')) }}</td>
                        <td class="p-2">{{ $eventTime($event->occurred_at) }}</td>
                        <td class="p-2">{{ $eventTime($event->delivered_at) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
