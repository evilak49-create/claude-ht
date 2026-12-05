<?php

namespace App\Models\Concerns;

use App\Services\OrderNumber;
use Illuminate\Database\Eloquent\Model;

trait HasOrderNumber
{
    public static function bootHasOrderNumber(): void
    {
        static::creating(function (Model $record): void {
            $record->setAttribute('order_no', OrderNumber::reserve($record->getConnection(), static::ORDER_PREFIX));
        });
    }
}
