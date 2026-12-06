@props(['icon', 'context', 'summary', 'records', 'empty'])

<div class="admin-records">
    <header class="admin-records-summary">
        <div class="admin-records-icon" aria-hidden="true"><x-filament::icon :icon="$icon" /></div>
        <div class="admin-records-context">
            <p class="admin-records-caption">{{ $context }}</p>
            <p class="admin-records-count">{{ $summary }}</p>
        </div>
        @isset($metrics)
            <dl class="admin-records-metrics">{{ $metrics }}</dl>
        @endisset
    </header>

    @if ($records->isEmpty())
        <p class="admin-records-empty">{{ $empty }}</p>
    @else
        @isset($listCaption)
            <p class="admin-records-caption">{{ $listCaption }}</p>
        @endisset
        <ol class="admin-records-list" role="list">{{ $slot }}</ol>
    @endif
</div>
