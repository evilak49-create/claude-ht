<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RentalProject extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'cost_cents' => 'integer',
            'daily_cents' => 'integer',
            'days' => 'integer',
            'application_fields' => 'array',
            'is_open' => 'boolean',
            'show_on_home' => 'boolean',
        ];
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
