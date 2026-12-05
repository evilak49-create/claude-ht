@php($workspace = app(\App\Support\AdminWorkspace::class)->navigation())
<div class="ops-top-context">
    <a class="ops-workspace-brand" href="{{ $workspace['home'] }}">
        <span class="ops-brand-symbol"><x-filament::icon icon="heroicon-o-building-office-2" /></span>
        <span>租赁网<span class="ops-brand-subtitle">管理后台</span></span>
    </a>
    <nav class="ops-breadcrumbs" aria-label="当前位置">
        <a href="{{ $workspace['home'] }}" aria-label="后台首页"><x-filament::icon icon="heroicon-o-home" /></a>
        @if ($workspace['active'])
            <span class="ops-separator" aria-hidden="true">/</span><span>{{ $workspace['active']['label'] }}</span>
        @endif
        @if ($workspace['page'] && $workspace['active']['label'] !== $workspace['page']['label'])
            <span class="ops-separator" aria-hidden="true">/</span><strong>{{ $workspace['page']['label'] }}</strong>
        @endif
    </nav>
</div>