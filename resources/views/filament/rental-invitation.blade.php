<dl class="space-y-4 break-all">
    <div>
        <dt class="font-medium">账号</dt>
        <dd>{{ $email }}</dd>
    </div>
    <div>
        <dt class="font-medium">登录链接</dt>
        <dd>{{ $url ?? '未找到登录链接' }}</dd>
    </div>
    @if ($url)
        <x-filament::button type="button" x-data x-on:click="window.navigator.clipboard.writeText(@js($url))">
            复制登录链接
        </x-filament::button>
    @endif
</dl>
