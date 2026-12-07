<?php

namespace Tests\Feature;

use App\Models\PromotionChannel;
use App\Models\PromotionDomain;
use App\Models\User;
use App\Services\PromotionTracking;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class PromotionTrackingTest extends TestCase
{
    use RefreshDatabase;

    public function test_meta_visit_is_sent_once_with_no_raw_account_details(): void
    {
        $channel = $this->channel('facebook', '123456789');
        $browser = (string) Str::uuid();
        $data = ['channel' => $channel->id, 'visitor' => $browser, 'fbclid' => 'test-click'];
        $this->withHeader('User-Agent', 'TestAgent')->postJson('/api/v1/promotion/visit', $data)->assertOk();
        $this->postJson('/api/v1/promotion/visit', $data)->assertOk();
        $this->assertDatabaseCount('promotion_events', 1);
        Http::fake(['https://graph.facebook.com/*' => Http::response(['events_received' => 1])]);

        app(PromotionTracking::class)->deliverPending();
        app(PromotionTracking::class)->deliverPending();

        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['data'][0]['event_name'] === 'PageView'
            && $request['data'][0]['user_data']['client_user_agent'] === 'TestAgent'
            && ! isset($request['data'][0]['user_data']['ph'])
            && ! str_contains($request->url(), 'test-secret'));
        $this->assertDatabaseHas('promotion_events', ['state' => 'delivered', 'attempts' => 1]);
        $this->assertStringNotContainsString('test-secret', (string) DB::table('promotion_channels')->value('tracking_token'));
    }

    public function test_vendor_logical_error_retries_and_gtm_ack_is_member_scoped(): void
    {
        $tiktok = $this->channel('tiktok', 'PIXEL123');
        $member = User::factory()->create(['promotion_channel_id' => $tiktok->id]);
        app(PromotionTracking::class)->member($member, 'first_rental');
        Http::fake(['https://business-api.tiktok.com/*' => Http::sequence()->push(['code' => 50000])->push(['code' => 0])]);
        app(PromotionTracking::class)->deliverPending();
        $this->assertDatabaseHas('promotion_events', ['state' => 'pending', 'attempts' => 1]);
        $this->travel(11)->minutes();
        app(PromotionTracking::class)->deliverPending();
        $this->assertDatabaseHas('promotion_events', ['state' => 'delivered', 'attempts' => 2]);
        Http::assertSent(fn ($request) => $request['data'][0]['event'] === 'FirstRental' && $request->hasHeader('Access-Token', 'test-secret'));

        $gtm = $this->channel('gtm', 'GTM-ABC123');
        $user = User::factory()->create(['promotion_channel_id' => $gtm->id]);
        app(PromotionTracking::class)->member($user, 'registration_complete');
        $event = $this->withToken($user->issueApiToken())->getJson('/api/v1/promotion/events')->assertOk()
            ->assertJsonPath('data.0.container_id', 'GTM-ABC123')->json('data.0.event_id');
        $this->withToken($member->issueApiToken())->postJson('/api/v1/promotion/events/ack', ['event_ids' => [$event]])->assertOk();
        $this->withToken($user->issueApiToken())->getJson('/api/v1/promotion/events')->assertJsonCount(1, 'data');
        $this->postJson('/api/v1/promotion/events/ack', ['event_ids' => [$event]])->assertOk();
        $this->getJson('/api/v1/promotion/events')->assertJsonCount(0, 'data');
    }

    public function test_successful_registration_and_first_approved_rental_track_original_channel(): void
    {
        $channel = $this->channel('facebook', '123456789');
        $channel->update(['tracking_test_code' => 'TEST123']);
        $visitor = (string) Str::uuid();
        $this->withHeader('User-Agent', 'TestAgent')->postJson('/api/v1/promotion/visit', ['channel' => $channel->id, 'visitor' => $visitor])->assertOk();

        Str::createRandomStringsUsing(fn () => 'A7F9');
        try {
            $captcha = $this->getJson('/api/v1/auth/register/captcha')->assertOk()->json('data.id');
        } finally {
            Str::createRandomStringsNormally();
        }
        $memberId = $this->postJson('/api/v1/auth/register', [
            'phone' => '+6589992222', 'password' => 'member-password', 'password_confirmation' => 'member-password',
            'promotion_visitor' => $visitor, 'captcha_id' => $captcha, 'captcha_answer' => 'a7f9', 'telegram' => 'tracking_test',
        ])->assertCreated()->json('data.member.id');
        $owner = User::query()->findOrFail($memberId);
        $project = \App\Models\RentalProject::query()->create([
            'name' => 'Attribution project', 'cost_cents' => 0, 'daily_cents' => 500, 'days' => 2, 'application_fields' => [],
        ]);
        $reviewer = \App\Models\Administrator::query()->create(['name' => 'Operator', 'email' => 'review@example.test', 'password' => 'test-password']);
        foreach ([1, 2] as $item) {
            $order = \App\Models\RentalApplication::query()->create([
                'user_id' => $owner->id, 'rental_project_id' => $project->id, 'project_name' => $project->name,
                'daily_cents' => 500, 'days' => 2, 'status' => 'pending', 'cost_cents' => 0, 'account_data' => [], 'application_fields' => [],
                'terms_version' => 1, 'terms_snapshot' => 'Terms',
            ]);
            app(\App\Services\RentalWorkflow::class)->review($order->id, $reviewer->id, true);
        }

        $this->assertDatabaseCount('promotion_events', 3);
        $this->assertDatabaseHas('promotion_events', ['user_id' => $memberId, 'event' => 'registration_complete', 'promotion_channel_id' => $channel->id]);
        $this->assertDatabaseHas('promotion_events', ['user_id' => $memberId, 'event' => 'first_rental', 'promotion_channel_id' => $channel->id]);
        $channel->update(['tracking_test_code' => null]);
        Http::fake(['https://graph.facebook.com/*' => Http::response(['events_received' => 1])]);
        app(PromotionTracking::class)->deliverPending();
        Http::assertSent(fn ($request) => $request['test_event_code'] === 'TEST123'
            && $request['data'][0]['event_name'] === 'FirstRental');
    }

    private function channel(string $provider, string $id): PromotionChannel
    {
        $domain = PromotionDomain::query()->firstOrCreate(['host' => 'tracking.example.test']);
        return PromotionChannel::query()->create([
            'promotion_domain_id' => $domain->id, 'name' => $provider,
            'tracking_type' => $provider, 'tracking_id' => $id,
            'tracking_token' => $provider === 'gtm' ? null : 'test-secret',
        ]);
    }
}
