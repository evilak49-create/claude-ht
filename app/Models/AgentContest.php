<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Carbon\CarbonImmutable;

class AgentContest extends Model
{
    protected $fillable = [
        'number', 'sequence', 'starts_at', 'ends_at', 'next_starts_at', 'prize_cents',
        'first_prize_bps', 'second_prize_bps', 'third_prize_bps',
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
        return self::allocatePrizes($cents, [
            1 => $this->first_prize_bps ?? 5000,
            2 => $this->second_prize_bps ?? 3000,
            3 => $this->third_prize_bps ?? 2000,
        ]);
    }

    public static function allocatePrizes(int $cents, array $shares): array
    {
        $prizes = [];
        $remainders = [];
        foreach ($shares as $rank => $share) {
            $oddCents = ($cents % 10000) * $share;
            $prizes[$rank] = intdiv($cents, 10000) * $share + intdiv($oddCents, 10000);
            $remainders[$rank] = $oddCents % 10000;
        }
        arsort($remainders);
        $remaining = $cents - array_sum($prizes);
        foreach (array_slice(array_keys($remainders), 0, $remaining) as $rank) {
            $prizes[$rank]++;
        }

        return $prizes;
    }

    public function claimDeadline(): ?CarbonImmutable
    {
        if ($this->sequence === null) {
            return $this->next_starts_at;
        }

        return static::query()->where('sequence', '>', $this->sequence)->orderBy('sequence')->first()?->starts_at;
    }

    public function virtualEntries(): HasMany
    {
        return $this->hasMany(AgentContestVirtualEntry::class, 'contest_id');
    }

    public function rankings(): HasMany
    {
        return $this->hasMany(AgentContestRanking::class, 'contest_id');
    }
}
