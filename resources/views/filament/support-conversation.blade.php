@php
    $member = $conversation->member;
    $identity = $member ? ($member->phone ?: '#'.$member->id) : $conversation->guest_id;
    $contactFields = ['phone' => '手机号', 'email' => '邮箱', 'telegram' => 'Telegram', 'whatsapp' => 'WhatsApp'];
@endphp

<x-filament-panels::page>
<div class="ops-conversation ops-conversation-workspace">
    <nav class="ops-conversation-sidebar" aria-label="对话联系人">
        <h2 class="ops-conversation-list-heading">对话联系人</h2>
        <ul class="ops-conversation-list">
            @foreach ($contacts as $contact)
                @php
                    $active = $contact->is($conversation);
                    $contactName = $contact->member?->name ?: ($contact->member ? '会员' : '访客');
                    $contactIdentity = $contact->member
                        ? ($contact->member->phone ?: '#'.$contact->user_id)
                        : $contact->guest_id;
                @endphp
                <li>
                    <a class="ops-conversation-person" @if ($active) aria-current="page" @endif
                        href="{{ \App\Filament\Resources\SupportConversationResource::getUrl('view', ['record' => $contact, 'contacts' => $contacts->currentPage()]) }}">
                        <span class="ops-conversation-avatar" aria-hidden="true">{{ mb_substr($contactName, 0, 1) }}</span>
                        <span class="ops-conversation-person-text">
                            <strong>{{ $contactName }}</strong>
                            <span class="ops-conversation-person-id" title="{{ $contactIdentity }}">{{ $contactIdentity }}</span>
                            <span class="ops-conversation-person-preview">{{ $contact->latestExchange?->answer ?? $contact->latestExchange?->question }}</span>
                        </span>
                    </a>
                </li>
            @endforeach
        </ul>
        @if ($contacts->previousPageUrl() || $contacts->nextPageUrl())
            <div class="ops-conversation-pagination">
                @if ($contacts->previousPageUrl()) <a href="{{ $contacts->previousPageUrl() }}">上一页</a> @endif
                @if ($contacts->nextPageUrl()) <a href="{{ $contacts->nextPageUrl() }}">下一页</a> @endif
            </div>
        @endif
    </nav>

    <section class="ops-conversation-thread" aria-label="对话记录">
        <header class="ops-conversation-thread-header">
            <div class="ops-conversation-thread-identity">
                <span>{{ $member ? '会员账号' : '访客编号' }}</span>
                @if ($memberUrl)
                    <a href="{{ $memberUrl }}">{{ $identity }}</a>
                @else
                    <strong>{{ $identity }}</strong>
                @endif
            </div>
            <span class="ops-conversation-total">{{ $events->count() }} 条消息</span>
        </header>
        @if ($member)
            <details class="ops-conversation-member-details">
                <summary>会员资料</summary>
                <dl class="ops-conversation-contacts">
                    @foreach ($contactFields as $key => $label)
                        @if (filled($member->{$key}))
                            <div><dt>{{ $label }}</dt><dd>{{ $member->{$key} }}</dd></div>
                        @endif
                    @endforeach
                </dl>
            </details>
        @endif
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
</x-filament-panels::page>
