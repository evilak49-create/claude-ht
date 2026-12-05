<?php

namespace App\Models;

use App\Models\Concerns\HasOrderNumber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShopItem extends Model
{
    use HasOrderNumber;

    protected const ORDER_PREFIX = 'GM';

    public const STATES = ['owned' => '已购买', 'rented' => '出租中', 'rental_ended' => '出租期满',
        'awaiting_delivery' => '待交付', 'delivered' => '已交付', 'expired' => '已过期', 'cancelled' => '已取消'];

    protected $guarded = [];

    protected $hidden = ['delivery_details'];

    protected function casts(): array
    {
        return ['pickup_requested_at' => 'immutable_datetime', 'delivered_at' => 'immutable_datetime', 'delivery_details' => 'encrypted'];
    }

    public function shopOrder(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class);
    }

    public function rentalApplication(): BelongsTo
    {
        return $this->belongsTo(RentalApplication::class);
    }

    public function status(): string
    {
        return match (true) {
            $this->state === 'owned' && $this->shopOrder->action_deadline->lte(now()) => 'expired',
            $this->state === 'rented' && in_array($this->rentalApplication?->status, ['expired', 'cancelled'], true) => 'rental_ended',
            default => $this->state,
        };
    }
}
