<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use RuntimeException;

class OrderNumber
{
    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    public static function reserve(Connection $connection, ?string $prefix = null): string
    {
        $date = now(BusinessCalendar::TIMEZONE)->format('ymd');

        for ($attempt = 0; $attempt < 8; $attempt++) {
            // The original backfill calls this without a prefix and still uses 14-character numbers.
            $number = $prefix === null ? 'AI'.Str::random(12) : $prefix.'-'.$date.'-'.self::shortCode();
            if ($connection->table('order_numbers')->insertOrIgnore(['number' => $number])) {
                return $number;
            }
        }

        throw new RuntimeException('Could not reserve a unique order number.');
    }

    private static function shortCode(): string
    {
        $code = '';
        $last = strlen(self::ALPHABET) - 1;

        for ($i = 0; $i < 6; $i++) {
            $code .= self::ALPHABET[random_int(0, $last)];
        }

        return $code;
    }
}
