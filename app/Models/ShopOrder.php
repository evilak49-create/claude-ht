<?php

namespace App\Models;

use App\Models\Concerns\HasOrderNumber;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ShopOrder extends Model
{
    use HasOrderNumber;

    protected const ORDER_PREFIX = 'GM';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['action_deadline' => 'immutable_datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function rentalProject(): BelongsTo
    {
        return $this->belongsTo(RentalProject::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(ShopItem::class);
    }
}
