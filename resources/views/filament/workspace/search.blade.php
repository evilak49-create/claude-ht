@php($workspace = app(\App\Support\AdminWorkspace::class)->navigation())
<div class="ops-menu-search" data-ops-search>
    <button type="button" data-ops-search-open aria-label="搜索后台菜单">
        <x-filament::icon icon="heroicon-o-magnifying-glass" />
        <span>搜索菜单</span><kbd>Ctrl K</kbd>
    </button>
    <dialog class="ops-search-dialog" aria-label="搜索后台菜单">
        <div class="ops-search-header">
            <x-filament::icon icon="heroicon-o-magnifying-glass" />
            <input type="search" data-ops-search-query placeholder="输入菜单名称" aria-label="菜单名称" autocomplete="off">
            <button type="button" data-ops-search-close aria-label="关闭搜索">Esc</button>
        </div>
        <ul>
            @foreach ($workspace['groups'] as $group)
                @foreach ($group['items'] as $item)
                    <li data-ops-search-result>
                        <a href="{{ $item['url'] }}" @if ($item['newTab']) target="_blank" rel="noopener noreferrer" @endif>
                            <span>{{ $item['label'] }}</span><small>{{ $group['label'] }}</small>
                        </a>
                    </li>
                @endforeach
            @endforeach
        </ul>
        <p data-ops-search-empty hidden>没有匹配的菜单</p>
    </dialog>
</div>