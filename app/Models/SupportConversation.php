<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SupportConversation extends Model
{
    protected $fillable = ['user_id'];

    public function exchanges(): HasMany
    {
        return $this->hasMany(SupportExchange::class);
    }
}
