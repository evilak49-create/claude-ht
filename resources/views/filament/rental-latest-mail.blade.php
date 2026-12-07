<div class="space-y-4">
    @if ($failed)
        <p>暂时无法读取邮箱，请检查邮箱授权是否有效。</p>
    @elseif ($message)
        <h3 class="break-words font-semibold">{{ $message['subject'] ?: '无主题' }}</h3>
        @include('filament.rental-mail-body', ['message' => $message])
    @else
        <p>未找到符合项目官方邮件域名的邮件。</p>
    @endif
</div>
