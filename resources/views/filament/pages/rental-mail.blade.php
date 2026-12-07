<x-filament-panels::page>
    @if ($failed)
        <p>暂时无法读取邮箱，请检查邮箱授权是否有效。</p>
    @endif
    @forelse ($messages as $message)
        <x-filament::section>
            <x-slot name="heading"><span class="break-words">{{ $message['subject'] ?: '无主题' }}</span></x-slot>
            @include('filament.rental-mail-body', ['message' => $message])
        </x-filament::section>
    @empty
        @unless ($failed)
            <p>未找到符合项目官方邮件域名的邮件。</p>
        @endunless
    @endforelse
    <nav aria-label="邮件分页" class="flex gap-3">
        @if ($messages->previousPageUrl())
            <x-filament::button tag="a" :href="$messages->previousPageUrl()">上一页</x-filament::button>
        @endif
        @if ($messages->nextPageUrl())
            <x-filament::button tag="a" :href="$messages->nextPageUrl()">下一页</x-filament::button>
        @endif
    </nav>
</x-filament-panels::page>
