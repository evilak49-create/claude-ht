@php($workspace = app(\App\Support\AdminWorkspace::class)->navigation())
<nav class="ops-workspace-tabs" aria-label="已打开的工作页"
     data-ops-tabs data-account="{{ filament()->auth()->id() }}" data-home="{{ $workspace['home'] }}"
     data-page="{{ $workspace['page']['label'] ?? $workspace['active']['label'] ?? '后台' }}">
    <a class="ops-home-tab" href="{{ $workspace['home'] }}" aria-label="后台首页">
        <x-filament::icon icon="heroicon-o-home" />
    </a>
    <div class="ops-tab-list" data-ops-tab-list></div>
</nav>