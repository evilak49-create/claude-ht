@php
    $member = $conversation->member;
    $name = $member?->name ?? '游客';
    $contacts = ['phone' => '手机号', 'email' => '邮箱', 'telegram' => 'Telegram', 'whatsapp' => 'WhatsApp'];
@endphp

<div class="ops-conversation">
    <aside class="ops-conversation-sidebar" aria-label="访客资料">
        <div class="ops-conversation-person">
            <span class="ops-conversation-avatar" aria-hidden="true">{{ mb_substr($name, 0, 1) }}</span>
            <div>
                @if ($memberUrl)
                    <a href="{{ $memberUrl }}">{{ $name }}</a>
                @else
                    <strong>{{ $name }}</strong>
                @endif
                <p>{{ $member ? '会员 #'.$conversation->user_id : $conversation->guest_id }}</p>
            </div>
        </div>
        @if ($member)
            <dl class="ops-conversation-contacts">
                @foreach ($contacts as $key => $label)
                    @if (filled($member->{$key}))
                        <div><dt>{{ $label }}</dt><dd>{{ $member->{$key} }}</dd></div>
                    @endif
                @endforeach
            </dl>
        @endif
    </aside>

    <section class="ops-conversation-thread" aria-label="对话记录">
        <header class="ops-conversation-thread-header">
            <strong>对话记录</strong>
            <span>{{ $events->count() }} 条消息</span>
        </header>
        <div class="ops-conversation-scroll" tabindex="0" role="region" aria-label="消息列表"
            x-data x-init="$nextTick(() => $el.scrollTop = $el.scrollHeight)">
            @forelse ($events->groupBy(fn ($event) => $event['date']->copy()->timezone('Asia/Singapore')->format('Y-m-d')) as $day => $messages)
                <p class="ops-conversation-date"><time datetime="{{ $day }}">{{ $day }}</time></p>
                <ol class="ops-conversation-messages">
                    @foreach ($messages as $event)
                        @php($time = $event['date']->copy()->timezone('Asia/Singapore'))
                        <li class="ops-conversation-message {{ $event['exchange'] ? 'is-reply' : 'is-visitor' }}">
                            <div class="ops-conversation-bubble">
                                <div class="ops-conversation-message-meta">
                                    <strong>{{ $event['name'] }}</strong>
                                    <time datetime="{{ $time->toIso8601String() }}" title="{{ $time->format('Y-m-d H:i:s') }}">{{ $time->format('H:i') }}</time>
                                </div>
                                <p class="ops-conversation-text">{{ $event['text'] }}</p>
                                @if ($event['exchange']?->handoff_reason)
                                    <div class="ops-conversation-handoff">
                                        <p>转接原因 · {{ \App\Models\SupportExchange::HANDOFF_REASONS[$event['exchange']->handoff_reason] ?? $event['exchange']->handoff_reason }}</p>
                                        <p>链接点击 · {{ $event['exchange']->handoff_clicked_at?->timezone('Asia/Singapore')->format('Y-m-d H:i:s') ?? '—' }}</p>
                                    </div>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ol>
            @empty
                <p class="ops-conversation-date">暂无消息</p>
            @endforelse
        </div>
    </section>
</div>
