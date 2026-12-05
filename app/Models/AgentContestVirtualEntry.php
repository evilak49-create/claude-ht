<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentContestVirtualEntry extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'last_updated_at' => 'immutable_datetime',
            'reached_at' => 'immutable_datetime',
            'next_update_at' => 'immutable_datetime',
        ];
    }

    public function contest(): BelongsTo
    {
        return $this->belongsTo(AgentContest::class);
    }
}
