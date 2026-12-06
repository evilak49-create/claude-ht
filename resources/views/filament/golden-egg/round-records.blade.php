@php
    $timezone = \App\Services\BusinessCalendar::TIMEZONE;
    $icon = $isInviteList ? 'heroicon-o-user-group' : 'heroicon-o-sparkles';
    $timeLabel = $isInviteList ? '注册时间' : '砸蛋时间';
@endphp

<div class="egg-records">
    <header class="egg-records-summary">
        <div class="egg-records-icon" aria-hidden="true"><x-filament::icon :icon="$icon" /></div>
        <div class="egg-records-context">
            <p class="egg-records-round">第 {{ $round->number }} 轮 · {{ $round->user?->phone ?: '会员 #'.$round->user_id }}</p>
            <p class="egg-records-count">{{ $records->count() }} {{ $isInviteList ? '位好友' : '次砸蛋' }}</p>
        </div>
        @if (! $isInviteList)
            <dl class="egg-records-wallet">
                <dt>奖励流水 ID</dt>
                <dd>{{ $walletEntryId ? '#'.$walletEntryId : '暂无流水' }}</dd>
            </dl>
        @endif
    </header>

    @if ($records->isEmpty())
        <p class="egg-records-empty">{{ $isInviteList ? '本轮暂无好友注册' : '本轮暂无砸蛋记录' }}</p>
    @else
        <p class="egg-records-zone">{{ $timeLabel }}（UTC+8）</p>
        <ol class="egg-records-list" role="list">
            @foreach ($records as $entry)
                @php
                    $date = \Carbon\CarbonImmutable::parse($isInviteList ? $entry->pivot->created_at : $entry->created_at, 'UTC')->setTimezone($timezone);
                @endphp
                @if ($isInviteList)
                    <li class="egg-records-row egg-records-friend">
                        <div class="egg-records-member">
                            <span class="egg-records-avatar" aria-hidden="true"><x-filament::icon icon="heroicon-o-user" /></span>
                            <div>
                                <strong>{{ $entry->name ?: ($entry->phone ?: '会员 #'.$entry->id) }}</strong>
                                @if ($entry->name && $entry->phone)
                                    <span><bdi>{{ $entry->phone }}</bdi></span>
                                @endif
                            </div>
                        </div>
                        <time datetime="{{ $date->toIso8601String() }}">{{ $date->format('Y-m-d H:i:s') }}</time>
                    </li>
                @else
                    <li class="egg-records-row egg-records-smash">
                        <time datetime="{{ $date->toIso8601String() }}">{{ $date->format('Y-m-d H:i:s') }}</time>
                        <dl class="egg-records-amounts">
                            @foreach (['本次奖励' => $entry->awarded_cents, '累计金额' => $entry->progress_cents, '实际入账' => $entry->credited_cents] as $label => $cents)
                                <div @class(['egg-records-award' => $loop->first, 'egg-records-credit' => $loop->last && $cents > 0])>
                                    <dt>{{ $label }}</dt>
                                    <dd>USD {{ number_format($cents / 100, 2) }}</dd>
                                </div>
                            @endforeach
                        </dl>
                    </li>
                @endif
            @endforeach
        </ol>
    @endif
</div>
