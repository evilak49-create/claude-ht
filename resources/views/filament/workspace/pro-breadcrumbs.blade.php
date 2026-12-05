@php($workspace = app(\App\Support\AdminWorkspace::class)->navigation())
<nav class="admin-pro-breadcrumbs" aria-label="当前位置">
    <a href="{{ $workspace['home'] }}" data-ops-navigate>运营后台</a>
    @if ($workspace['active'])
        <span aria-hidden="true">/</span><span>{{ $workspace['active']['label'] }}</span>
    @endif
    @if ($workspace['page'] && $workspace['page']['label'] !== $workspace['active']['label'])
        <span aria-hidden="true">/</span><span aria-current="page">{{ $workspace['page']['label'] }}</span>
    @endif
</nav>

@include('filament.workspace.tabs', ['workspace' => $workspace])
