<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use RuntimeException;

class OrderNumber
{
    public static function reserve(Connection $connection): string
    {
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $number = 'AI'.Str::random(12);
            if ($connection->table('order_numbers')->insertOrIgnore(['number' => $number])) {
                return $number;
            }
        }

        throw new RuntimeException('Could not reserve a unique order number.');
    }
}
