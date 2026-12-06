<?php

namespace Tests\Feature;

use App\Models\Administrator;
use App\Models\PromotionChannel;
use App\Models\PromotionDomain;
use App\Models\User;
use App\Services\ChannelAttribution;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PromotionChannelTest extends TestCase
{
    use RefreshDatabase;

    public function test_last_valid_visit_and_report_use_independent_event_dates(): void
    {
        $domain = PromotionDomain::query()->create(['host' => 'promo.example.test', 'enabled' => true]);
        $first = PromotionChannel::query()->create(['promotion_domain_id' => $domain->id, 'name' => 'A']);
        $second = PromotionChannel::query()->create(['promotion_domain_id' => $domain->id, 'name' => 'B']);
        $visitor = (string) Str::uuid();
        $service = app(ChannelAttribution::class);

        $this->travelTo(CarbonImmutable::parse('2026-12-04 15:00 UTC'));
        $this->postJson('/api/v1/promotion/visit', ['channel' => $first->id, 'visitor' => $visitor])->assertOk();
        $this->travelTo(CarbonImmutable::parse('2026-12-04 16:00 UTC'));
        $this->postJson('/api/v1/promotion/visit', ['channel' => $second->id, 'visitor' => $visitor])->assertOk();
        $this->assertSame($second->id, $service->latest($visitor));

        User::factory()->create([
            'promotion_channel_id' => $second->id, 'created_at' => '2026-12-04 16:01:00',
            'first_rental_at' => '2026-12-05 16:00:00',
        ]);
        DB::table('promotion_costs')->insert(['promotion_channel_id' => $second->id, 'day' => '2026-12-05', 'amount_cents' => 12000]);
        $this->assertSame(1, $service->report($second->id, '2026-12-05', '2026-12-05')['registrations']);
        $this->assertSame(0, $service->report($second->id, '2026-12-05', '2026-12-05')['rentals']);
        $this->assertSame('120.00 USD', $service->report($second->id, '2026-12-05', '2026-12-06')['cost_rentals']);
        $this->assertSame('120.00 USD', $service->report($second->id)['cost_rentals']);
        $this->assertSame(0, $service->report($second->id, until: '2026-12-05')['rentals']);
        $this->assertSame(0, $service->report($second->id, from: '2026-12-06')['registrations']);

        $admin = Administrator::query()->create(['name' => 'Operator', 'email' => 'admin@example.test', 'password' => 'test-password']);
        $this->actingAs($admin, 'admin');
        foreach (['/admin', '/admin/promotion-channels', '/admin/promotion-domains', '/admin/sweep-funds', '/admin/deposit-query-settings', '/admin/payments/payout-accounts'] as $page) {
            $this->get($page)->assertOk();
        }
    }
}
