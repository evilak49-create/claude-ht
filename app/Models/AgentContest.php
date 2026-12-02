<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AgentContest extends Model
{
    protected $fillable = [
        'number', 'starts_at', 'ends_at', 'next_starts_at', 'prize_cents',
        'first_filler_phone', 'second_filler_phone', 'third_filler_phone', 'settled_at',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'next_starts_at' => 'immutable_datetime',
            'settled_at' => 'immutable_datetime',
        ];
    }

    public function prizes(): array
    {
        $cents = (int) $this->prize_cents;
        $shares = [1 => 50, 2 => 30, 3 => 20];
        $prizes = [];
        $remainders = [];
        foreach ($shares as $rank => $share) {
            $oddCents = ($cents % 100) * $share;
            $prizes[$rank] = intdiv($cents, 100) * $share + intdiv($oddCents, 100);
            $remainders[$rank] = $oddCents % 100;
        }
        arsort($remainders);
        $remaining = $cents - array_sum($prizes);
        foreach (array_slice(array_keys($remainders), 0, $remaining) as $rank) {
            $prizes[$rank]++;
        }

        return $prizes;
    }

    public function rankings(): HasMany
    {
        return $this->hasMany(AgentContestRanking::class, 'contest_id');
    }
}
