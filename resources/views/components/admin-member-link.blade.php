@props(['member'])

@php($url = \App\Filament\Resources\MemberResource::detailUrl($member))

@if ($url)
    <x-filament::link :href="$url">{{ $slot }}</x-filament::link>
@else
    {{ $slot }}
@endif
