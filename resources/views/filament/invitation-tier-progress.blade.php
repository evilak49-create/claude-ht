@php($claimedCount = $members->whereNotNull('claimed_at')->count())

<x-admin-records icon="heroicon-o-user-group" :context="$task.' · 第 '.$tier->position.' 档'"
    :summary="$members->count().' 位达标会员'" :records="$members" empty="本档暂无达标会员">
    <x-slot:metrics>
        <div><dt>已领取</dt><dd>{{ $claimedCount }} 人</dd></div>
        <div><dt>待领取</dt><dd>{{ $members->count() - $claimedCount }} 人</dd></div>
    </x-slot:metrics>

    @foreach ($members as $member)
        <li class="admin-records-row">
            <header class="admin-records-row-header">
                <div class="admin-records-member">
                    <span class="admin-records-avatar" aria-hidden="true"><x-filament::icon icon="heroicon-o-user" /></span>
                    <div>
                        <x-admin-member-link :member="$member">
                            <strong>{{ $member->name ?: ($member->phone ?: '会员 #'.$member->id) }}</strong>
                            @if ($member->name && $member->phone)
                                <span><bdi>{{ $member->phone }}</bdi></span>
                            @endif
                        </x-admin-member-link>
                    </div>
                </div>
                <x-filament::badge :color="$member->claimed_at ? 'success' : 'warning'">
                    {{ $member->claimed_at ? '已领取' : '待领取' }}
                </x-filament::badge>
            </header>
            @if ($member->claimed_at)
                <dl class="admin-records-fields">
                    <div><dt>领取金额</dt><dd>USD {{ number_format($member->credited_cents / 100, 2) }}</dd></div>
                    <div><dt>领取时间（UTC+8）</dt><dd><x-admin-record-time :value="$member->claimed_at" /></dd></div>
                </dl>
            @endif
        </li>
    @endforeach
</x-admin-records>
