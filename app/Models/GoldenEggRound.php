<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class GoldenEggRound extends Model
{
    protected function casts(): array
    {
        return ['completed_at' => 'immutable_datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function invitees(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'golden_egg_invites', 'round_id', 'invitee_id')->withPivot('created_at');
    }
}
