<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ChannelAttribution
{
    public function visit(int $id, string $visitor): void
    {
        $channel = DB::table('promotion_channels')->where('id', $id)->exists();
        abort_unless($channel, 404);
        $now = CarbonImmutable::now();
        DB::table('promotion_visits')->upsert([[
            'promotion_channel_id' => $id, 'visitor' => $this->key($visitor),
            'day' => $now->setTimezone(BusinessCalendar::TIMEZONE)->toDateString(), 'visited_at' => $now->format('Y-m-d H:i:s.u'),
        ]], ['promotion_channel_id', 'visitor', 'day'], ['visited_at']);
    }

    public function latest(?string $visitor): ?int
    {
        if (! $visitor) {
            return null;
        }
        return DB::table('promotion_visits')->where('visitor', $this->key($visitor))
            ->orderByDesc('visited_at')->orderByDesc('id')->value('promotion_channel_id');
    }

    public function report(int $id, string $from, string $until): array
    {
        $start = BusinessCalendar::dayStart($from);
        $end = CarbonImmutable::parse($until, BusinessCalendar::TIMEZONE)->addDay()->startOfDay()->utc();
        $members = DB::table('users')->where('promotion_channel_id', $id);
        $visits = DB::table('promotion_visits')->where('promotion_channel_id', $id)->whereBetween('day', [$from, $until])
            ->distinct()->count('visitor');
        $registered = (clone $members)->where('created_at', '>=', $start)->where('created_at', '<', $end)->count();
        $activated = (clone $members)->where('first_rental_at', '>=', $start)->where('first_rental_at', '<', $end)->count();
        $spend = (int) DB::table('promotion_costs')->where('promotion_channel_id', $id)->whereBetween('day', [$from, $until])->sum('amount_cents');
        $average = fn (int $count): string => $count === 0 ? '—' : number_format($spend / $count / 100, 2).' USD';

        return ['visits' => $visits, 'registrations' => $registered, 'rentals' => $activated, 'spend' => $spend,
            'cost_visits' => $average($visits), 'cost_registrations' => $average($registered), 'cost_rentals' => $average($activated)];
    }

    private function key(string $visitor): string
    {
        return hash('sha256', strtolower($visitor));
    }
}
