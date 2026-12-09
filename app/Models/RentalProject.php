<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RentalProject extends Model
{
    protected $guarded = [];

    protected $attributes = ['shop_rental_enabled' => true];

    public const DEFAULT_FIELDS = [
        ['key' => 'account', 'label' => '账号', 'type' => 'text', 'required' => true],
        ['key' => 'password', 'label' => '密码', 'type' => 'password', 'required' => true],
        ['key' => 'notes', 'label' => '补充说明', 'type' => 'textarea', 'required' => false],
    ];

    public function rentalApplications(): HasMany
    {
        return $this->hasMany(RentalApplication::class);
    }

    public function shopOrders(): HasMany
    {
        return $this->hasMany(ShopOrder::class);
    }

    public function registrationTutorial(): BelongsTo
    {
        return $this->belongsTo(HelpArticle::class, 'registration_tutorial_id');
    }

    protected function casts(): array
    {
        return [
            'cost_cents' => 'integer',
            'sale_price_cents' => 'integer',
            'pickup_fee_cents' => 'integer',
            'daily_cents' => 'integer',
            'days' => 'integer',
            'minimum_subscription_days' => 'integer',
            'application_fields' => 'array',
            'is_open' => 'boolean',
            'shop_rental_enabled' => 'boolean',
            'show_on_home' => 'boolean',
        ];
    }

    public function allowsShopRental(): bool
    {
        return $this->is_open && $this->shop_rental_enabled;
    }

    public function quote(): array
    {
        $total = $this->daily_cents * $this->days;

        return [
            'cost_cents' => $this->cost_cents,
            'daily_cents' => $this->daily_cents,
            'days' => $this->days,
            'total_cents' => $total,
            'return_percent' => $this->cost_cents ? round(($total - $this->cost_cents) / $this->cost_cents * 100, 2) : null,
        ];
    }
}
