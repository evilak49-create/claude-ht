<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PromotionChannel extends Model
{
    protected $fillable = ['promotion_domain_id', 'name', 'tracking_type', 'tracking_id', 'tracking_token', 'tracking_test_code', 'note'];

    protected $hidden = ['tracking_token'];

    protected function casts(): array
    {
        return ['tracking_token' => 'encrypted'];
    }

    public function domain(): BelongsTo
    {
        return $this->belongsTo(PromotionDomain::class, 'promotion_domain_id');
    }

    public function publicLink(): string
    {
        return 'https://'.$this->domain->host.'/?c='.$this->id;
    }
}
