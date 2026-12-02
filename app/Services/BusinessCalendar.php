<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use DateTimeInterface;

class BusinessCalendar
{
    public const TIMEZONE = 'Asia/Singapore';

    public static function dayStart(?string $date = null): CarbonImmutable
    {
        return ($date
            ? CarbonImmutable::parse($date, self::TIMEZONE)
            : CarbonImmutable::now(self::TIMEZONE))->startOfDay()->utc();
    }

    public static function firstPayout(DateTimeInterface $date): CarbonImmutable
    {
        return CarbonImmutable::instance($date)->setTimezone(self::TIMEZONE)->addDay()->setTime(12, 0)->utc();
    }
}
