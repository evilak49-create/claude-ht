<div class="space-y-4">
    @if ($conversation->member)
        <dl class="grid gap-2 rounded-lg border border-gray-200 p-4 dark:border-gray-700">
            <div>
                <dt class="font-semibold">会员</dt>
                <dd>
                    @if ($memberUrl)
                        <a class="underline" href="{{ $memberUrl }}">#{{ $conversation->user_id }} {{ $conversation->member->name }}</a>
                    @else
                        #{{ $conversation->user_id }} {{ $conversation->member->name }}
                    @endif
                </dd>
            </div>
            @foreach (['phone' => '手机号', 'email' => '邮箱', 'telegram' => 'Telegram', 'whatsapp' => 'WhatsApp'] as $key => $label)
                <div><dt class="font-semibold">{{ $label }}</dt><dd>{{ $conversation->member->{$key} ?: '—' }}</dd></div>
            @endforeach
        </dl>
    @else
        <p>游客 {{ $conversation->guest_id }}</p>
    @endif
    <ol class="space-y-3">
        @foreach ($events as $event)
            <li class="rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                <p class="font-semibold">{{ $event['name'] }} · {{ $event['date']->timezone('Asia/Singapore')->format('Y-m-d H:i:s') }}</p>
                <p class="break-words whitespace-pre-wrap">{{ $event['text'] }}</p>
                @if ($event['exchange']?->handoff_reason)
                    <p>转接原因 {{ \App\Models\SupportExchange::HANDOFF_REASONS[$event['exchange']->handoff_reason] ?? $event['exchange']->handoff_reason }}</p>
                    <p>链接点击 {{ $event['exchange']->handoff_clicked_at?->timezone('Asia/Singapore')->format('Y-m-d H:i:s') ?? '—' }}</p>
                @endif
            </li>
        @endforeach
    </ol>
</div>
