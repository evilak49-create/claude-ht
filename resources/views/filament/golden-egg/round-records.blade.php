@php
    $icon = $isInviteList ? 'heroicon-o-user-group' : 'heroicon-o-sparkles';
@endphp

<x-admin-records :icon="$icon" :summary="$records->count().($isInviteList ? ' 位好友' : ' 次砸蛋')"
    :records="$records" :empty="$isInviteList ? '本轮暂无好友注册' : '本轮暂无砸蛋记录'">
    <x-slot:context>
        第 {{ $round->number }} 轮 ·
        <x-admin-member-link :member="$round->user">{{ $round->user?->phone ?: ($round->user?->name ?: '会员 #'.$round->user_id) }}</x-admin-member-link>
    </x-slot:context>
    @unless ($isInviteList)
        <x-slot:metrics>
            <div><dt>奖励流水 ID</dt><dd>{{ $walletEntryId ? '#'.$walletEntryId : '暂无流水' }}</dd></div>
        </x-slot:metrics>
    @endunless

    <x-slot:listCaption>{{ $isInviteList ? '注册时间' : '砸蛋时间' }}（UTC+8）</x-slot:listCaption>

    @foreach ($records as $entry)
        @if ($isInviteList)
            <li class="admin-records-row admin-records-friend">
                <div class="admin-records-member">
                    <span class="admin-records-avatar" aria-hidden="true"><x-filament::icon icon="heroicon-o-user" /></span>
                    <div>
                        <x-admin-member-link :member="$entry">
                            <strong>{{ $entry->name ?: ($entry->phone ?: '会员 #'.$entry->id) }}</strong>
                            @if ($entry->name && $entry->phone)
                                <span><bdi>{{ $entry->phone }}</bdi></span>
                            @endif
                        </x-admin-member-link>
                    </div>
                </div>
                <x-admin-record-time :value="$entry->pivot->created_at" />
            </li>
        @else
            <li class="admin-records-row admin-records-smash">
                <x-admin-record-time :value="$entry->created_at" />
                <dl class="admin-records-fields admin-records-amounts">
                    @foreach (['本次奖励' => $entry->awarded_cents, '累计金额' => $entry->progress_cents, '实际入账' => $entry->credited_cents] as $label => $cents)
                        <div @class(['admin-records-award' => $loop->first, 'admin-records-credit' => $loop->last && $cents > 0])>
                            <dt>{{ $label }}</dt>
                            <dd>USD {{ number_format($cents / 100, 2) }}</dd>
                        </div>
                    @endforeach
                </dl>
            </li>
        @endif
    @endforeach
</x-admin-records>
