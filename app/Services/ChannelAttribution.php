<?php

namespace App\Services;

use App\Models\PromotionChannel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class ChannelAttribution
{
    public function visit(int $id, string $visitor, array $context = []): ?array
    {
        $channel = PromotionChannel::query()->findOrFail($id);
        $now = CarbonImmutable::now();
        $day = $now->setTimezone(BusinessCalendar::TIMEZONE)->toDateString();
        $key = $this->key($visitor);
        $tracking = app(PromotionTracking::class);
        $context = match ($channel->tracking_type) {
            'facebook' => array_intersect_key($context, array_flip(['ip', 'ua', 'fbc'])),
            'tiktok' => array_intersect_key($context, array_flip(['ip', 'ua', 'ttclid'])),
            default => [],
        };
        $context['external'] = $tracking->identity('visitor:'.$key);

        return DB::transaction(function () use ($channel, $id, $day, $key, $now, $context, $tracking): ?array {
            $previous = DB::table('promotion_visits')->where([
                'promotion_channel_id' => $id, 'visitor' => $key, 'day' => $day,
            ])->value('tracking_context');
            $context += $previous ? json_decode(Crypt::decryptString($previous), true, flags: JSON_THROW_ON_ERROR) : [];
            DB::table('promotion_visits')->upsert([[
                'promotion_channel_id' => $id, 'visitor' => $key,
                'day' => $day, 'visited_at' => $now->format('Y-m-d H:i:s.u'),
                'tracking_context' => in_array($channel->tracking_type, ['facebook', 'tiktok'], true)
                    ? Crypt::encryptString(json_encode($context, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE))
                    : null,
            ]], ['promotion_channel_id', 'visitor', 'day'], ['visited_at', 'tracking_context']);

            return $tracking->visit($channel, $context['external'], $day, $context);
        }, 3);
    }

    public function latest(?string $visitor): ?int
    {
        return $this->attribution($visitor)['channel'];
    }

    public function attribution(?string $visitor): array
    {
        $visit = $visitor ? DB::table('promotion_visits')->where('visitor', $this->key($visitor))
            ->orderByDesc('visited_at')->orderByDesc('id')->first() : null;
        return [
            'channel' => $visit?->promotion_channel_id,
            'context' => $visit?->tracking_context
                ? json_decode(Crypt::decryptString($visit->tracking_context), true, flags: JSON_THROW_ON_ERROR) : null,
        ];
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
