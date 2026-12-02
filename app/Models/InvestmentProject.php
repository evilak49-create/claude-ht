<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InvestmentProject extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'price_cents' => 'integer',
            'daily_cents' => 'integer',
            'days' => 'integer',
            'is_open' => 'boolean',
        ];
    }

    public function quote(): array
    {
        return [
            'price_cents' => $this->price_cents,
            'daily_cents' => $this->daily_cents,
            'days' => $this->days,
            'total_per_share_cents' => $this->daily_cents * $this->days,
        ];
    }
}
