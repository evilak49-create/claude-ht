@props(['value'])

@if ($value)
    @php($date = \Carbon\CarbonImmutable::parse($value, 'UTC')->setTimezone(\App\Services\BusinessCalendar::TIMEZONE))
    <time datetime="{{ $date->toIso8601String() }}">{{ $date->format('Y-m-d H:i:s') }}</time>
@else
    <span>—</span>
@endif
