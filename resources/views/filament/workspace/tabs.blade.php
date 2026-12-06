<nav class="ops-workspace-tabs" aria-label="已打开的工作页"
     data-ops-tabs data-account="{{ filament()->auth()->id() }}" data-home="{{ $workspace['home'] }}"
     data-page="{{ $workspace['page']['label'] ?? $workspace['active']['label'] ?? '后台' }}">
    <a class="ops-home-tab" href="{{ $workspace['home'] }}" data-ops-navigate aria-label="后台首页">
        <x-filament::icon icon="heroicon-o-home" />
    </a>
    <div class="ops-tab-list" data-ops-tab-list></div>
    <button class="ops-close-all-tabs" type="button" data-ops-close-all-tabs hidden
            aria-label="关闭全部标签页" title="关闭全部标签页">
        <x-filament::icon icon="heroicon-o-x-mark" />
        <span>关闭全部</span>
    </button>
</nav>
