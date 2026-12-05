@php
    $workspace = app(\App\Support\AdminWorkspace::class)->navigation();
    $layout = [
        'groups' => $workspace['groups'],
        'home' => $workspace['home'],
        'name' => filament()->getUserName(filament()->auth()->user()),
        'security' => route('admin.security.setup'),
        'logout' => filament()->getLogoutUrl(),
        'csrf' => csrf_token(),
    ];
@endphp
<div id="admin-pro-layout-data" hidden data-layout="{{ json_encode($layout, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) }}"></div>
@persist('admin-pro-layout-'.filament()->auth()->id())
    <div id="admin-pro-layout" data-admin-pro-shell></div>
@endpersist
