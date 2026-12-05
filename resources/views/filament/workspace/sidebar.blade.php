@php($workspace = app(\App\Support\AdminWorkspace::class)->navigation())
@if ($workspace['active'])
    <div class="ops-workspace-navigation">
        <nav class="ops-module-rail" aria-label="后台模块">
            @foreach ($workspace['groups'] as $group)
                <a href="{{ $group['items'][0]['url'] }}" @if ($group['label'] === $workspace['active']['label']) aria-current="true" @endif>
                    <x-filament::icon :icon="$group['icon']" />
                    <span>{{ $group['label'] === '数据概览' ? '概览' : str_replace('管理', '', $group['label']) }}</span>
                </a>
            @endforeach
        </nav>
        <nav class="ops-module-menu" aria-label="{{ $workspace['active']['label'] }}菜单">
            <p class="ops-module-title">{{ $workspace['active']['label'] }}</p>
            @foreach ($workspace['active']['items'] as $item)
                <a href="{{ $item['url'] }}"
                   @if ($item['active']) aria-current="page" @endif
                   @if ($item['newTab']) target="_blank" rel="noopener noreferrer" @endif
                   @class(['ops-module-child' => $item['depth'] > 0])>
                    <x-filament::icon :icon="$item['icon'] ?? 'heroicon-o-document-text'" />
                    <span>{{ $item['label'] }}</span>
                </a>
            @endforeach
        </nav>
    </div>
@endif