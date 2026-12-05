<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PromotionDomain extends Model
{
    protected $fillable = ['host', 'enabled', 'note'];

    public function channels(): HasMany
    {
        return $this->hasMany(PromotionChannel::class);
    }
}
