<?php

namespace App\Services;

use App\Models\PromotionChannel;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class PromotionTracking
{
    private const PROVIDER_EVENTS = [
        'facebook' => ['channel_visit' => 'PageView', 'registration_complete' => 'CompleteRegistration', 'first_rental' => 'FirstRental'],
        'tiktok' => ['channel_visit' => 'Pageview', 'registration_complete' => 'CompleteRegistration', 'first_rental' => 'FirstRental'],
    ];

    public function visit(PromotionChannel $channel, string $visitor, string $day, array $context): ?array
    {
        $key = $this->eventKey($channel, 'channel_visit', $visitor.':'.$day);
        if ($channel->tracking_type === 'gtm' && $this->configured($channel)) {
            return $this->browserEvent($key, 'channel_visit', $channel->tracking_id, $channel->id);
        }

        $this->queue($channel, 'channel_visit', $key, null, $context + ['external' => $visitor]);

        return null;
    }

    public function member(User $user, string $event): void
    {
        if (! $user->promotion_channel_id || ! in_array($event, ['registration_complete', 'first_rental'], true)) {
            return;
        }

        $channel = PromotionChannel::query()->find($user->promotion_channel_id);
        if (! $channel) {
            return;
        }

        $context = $user->promotion_tracking_context ?? [];
        $context['external'] ??= $this->identity('member:'.$user->id);
        $this->queue($channel, $event, $this->eventKey($channel, $event, (string) $user->id), $user->id, $context);
    }

    public function pendingBrowser(int $userId): array
    {
        return DB::table('promotion_events')->where('user_id', $userId)->where('provider', 'gtm')
            ->where('state', 'browser')->whereExists(function ($query): void {
                $query->selectRaw('1')->from('promotion_channels')->whereColumn('promotion_channels.id', 'promotion_events.promotion_channel_id')
                    ->where('promotion_channels.tracking_type', 'gtm')->whereColumn('promotion_channels.tracking_id', 'promotion_events.destination');
            })->orderBy('id')->limit(30)->get()
            ->map(fn ($row) => $this->browserEvent($row->event_id, $row->event, $row->destination, $row->promotion_channel_id))->all();
    }

    public function acknowledgeBrowser(int $userId, array $eventIds): void
    {
        DB::table('promotion_events')->where('user_id', $userId)->where('provider', 'gtm')->where('state', 'browser')
            ->whereIn('event_id', $eventIds)->update(['state' => 'delivered', 'delivered_at' => now()]);
    }

    public function deliverPending(): void
    {
        $now = now();
        $query = DB::table('promotion_events')->whereIn('provider', ['facebook', 'tiktok'])
            ->whereIn('state', ['pending', 'sending'])->where('available_at', '<=', $now);

        foreach ((clone $query)->orderBy('id')->limit(20)->get() as $row) {
            $claimed = (clone $query)->where('id', $row->id)->where('attempts', $row->attempts)
                ->update(['state' => 'sending', 'attempts' => $row->attempts + 1, 'available_at' => now()->addMinutes(5)]);
            if ($claimed !== 1) {
                continue;
            }

            $attempt = $row->attempts + 1;
            $error = $row->attempts >= 6 ? 'retry_limit' : $this->deliver($row);
            DB::table('promotion_events')->where('id', $row->id)->where('attempts', $attempt)->update([
                'state' => $error === null ? 'delivered' : ($attempt >= 6 ? 'failed' : 'pending'),
                'available_at' => now()->addMinutes(min(60, 5 * $attempt)),
                'last_error' => $error,
                'delivered_at' => $error === null ? now() : null,
                'payload' => $error === null || $attempt >= 6 ? null : $row->payload,
            ]);
        }
    }

    public function identity(string $value): string
    {
        return hash_hmac('sha256', $value, (string) config('app.key'));
    }

    private function queue(PromotionChannel $channel, string $event, string $key, ?int $userId, array $context): void
    {
        if (! $this->configured($channel)) {
            return;
        }

        $browser = $channel->tracking_type === 'gtm';
        DB::table('promotion_events')->insertOrIgnore([
            'event_id' => $key, 'promotion_channel_id' => $channel->id, 'user_id' => $userId,
            'event' => $event, 'provider' => $channel->tracking_type, 'destination' => $channel->tracking_id,
            'payload' => $browser ? null : Crypt::encryptString(json_encode($context + ['url' => $channel->publicLink(), 'test_code' => $channel->tracking_test_code], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)),
            'state' => $browser ? 'browser' : 'pending', 'occurred_at' => now(), 'available_at' => now(),
        ]);
    }

    private function configured(PromotionChannel $channel): bool
    {
        $id = $channel->tracking_id ?? '';
        return match ($channel->tracking_type) {
            'facebook' => (bool) preg_match('/^\d{5,40}$/D', $id) && filled($channel->tracking_token),
            'tiktok' => (bool) preg_match('/^[A-Z0-9]{5,50}$/D', $id) && filled($channel->tracking_token),
            'gtm' => (bool) preg_match('/^GTM-[A-Z0-9]{3,40}$/D', $id),
            default => false,
        };
    }

    private function eventKey(PromotionChannel $channel, string $event, string $subject): string
    {
        return $this->identity($channel->id.':'.$event.':'.$subject);
    }

    private function browserEvent(string $id, string $event, string $container, int $channel): array
    {
        return ['event_id' => $id, 'event' => $event, 'container_id' => $container, 'channel_id' => $channel];
    }

    private function deliver(object $row): ?string
    {
        $channel = PromotionChannel::query()->find($row->promotion_channel_id);
        if (! $channel || $channel->tracking_type !== $row->provider || $channel->tracking_id !== $row->destination || ! $this->configured($channel)) {
            return 'destination_unavailable';
        }

        $time = CarbonImmutable::parse($row->occurred_at, 'UTC')->getTimestamp();
        if ($time < now()->subDays(7)->timestamp) {
            return 'expired';
        }

        $context = json_decode(Crypt::decryptString($row->payload), true, flags: JSON_THROW_ON_ERROR);
        $test = filled($context['test_code'] ?? null) ? ['test_event_code' => $context['test_code']] : [];
        $http = Http::acceptJson()->asJson()->connectTimeout(3)->timeout(6)->withoutRedirecting();

        try {
            $response = $row->provider === 'facebook'
                ? $http->withToken($channel->tracking_token)->post("https://graph.facebook.com/v25.0/{$row->destination}/events", [
                    'data' => [[
                        'event_name' => self::PROVIDER_EVENTS['facebook'][$row->event], 'event_time' => $time, 'event_id' => $row->event_id,
                        'action_source' => $row->event === 'first_rental' ? 'system_generated' : 'website',
                        'event_source_url' => $context['url'],
                        'user_data' => array_filter([
                            'external_id' => [$context['external']], 'client_user_agent' => $context['ua'] ?? null,
                            'client_ip_address' => $context['ip'] ?? null, 'fbc' => $context['fbc'] ?? null,
                        ]),
                    ]],
                ] + $test)
                : $http->withHeader('Access-Token', $channel->tracking_token)->post('https://business-api.tiktok.com/open_api/v1.3/event/track/', [
                    'event_source' => 'web', 'event_source_id' => $row->destination,
                    'data' => [[
                        'event' => self::PROVIDER_EVENTS['tiktok'][$row->event], 'event_time' => $time, 'event_id' => $row->event_id,
                        'user' => array_filter([
                            'external_id' => $context['external'], 'user_agent' => $context['ua'] ?? null,
                            'ip' => $context['ip'] ?? null, 'ttclid' => $context['ttclid'] ?? null,
                        ]),
                        'page' => ['url' => $context['url']],
                    ]],
                ] + $test);
        } catch (ConnectionException) {
            return 'connection_failed';
        }

        return $this->failure($response, $row->provider);
    }

    private function failure(Response $response, string $provider): ?string
    {
        if (! $response->successful()) {
            return 'http_'.$response->status();
        }

        return match ($provider) {
            'facebook' => (int) $response->json('events_received', 0) === 1 ? null : 'event_not_accepted',
            'tiktok' => (string) $response->json('code', 'unknown') === '0' ? null : 'event_not_accepted',
        };
    }
}
