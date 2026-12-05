<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SupportConversation extends Model
{
    protected $fillable = ['user_id', 'guest_id'];

    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function exchanges(): HasMany
    {
        return $this->hasMany(SupportExchange::class);
    }

    public function firstExchange(): HasOne
    {
        return $this->hasOne(SupportExchange::class)->oldestOfMany();
    }

    public function latestExchange(): HasOne
    {
        return $this->hasOne(SupportExchange::class)->ofMany(['updated_at' => 'max', 'id' => 'max']);
    }
}
