<?php

namespace Tests\Feature;

use App\Filament\Resources\PromotionChannelResource\Pages\ManagePromotionChannels;
use App\Models\Administrator;
use App\Models\PromotionChannel;
use App\Models\PromotionDomain;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class PromotionTrackingFormTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_requires_provider_specific_ids_and_required_tokens(): void
    {
        $domain = $this->authenticateOperator();
        $base = ['promotion_domain_id' => $domain->id, 'name' => 'Test channel'];
        $page = Livewire::test(ManagePromotionChannels::class);

        $page->callAction('create', data: [
            ...$base, 'tracking_type' => 'facebook', 'tracking_id' => 'GTM-TEST',
        ])->assertHasActionErrors(['tracking_id', 'tracking_token']);
        $page->unmountAction();
        $page->callAction('create', data: [
            ...$base, 'tracking_type' => 'tiktok', 'tracking_id' => 'TESTPIXEL1', 'tracking_token' => 'test-token', 'tracking_test_code' => 'TRACK-TEST',
        ])->assertHasNoActionErrors();
        $page->callAction('create', data: [
            ...$base, 'tracking_type' => 'gtm', 'tracking_id' => 'GTM-TEST',
        ])->assertHasNoActionErrors();

        $this->assertDatabaseHas('promotion_channels', ['tracking_type' => 'gtm', 'tracking_id' => 'GTM-TEST', 'tracking_token' => null]);
        $tiktok = PromotionChannel::query()->where('tracking_type', 'tiktok')->sole();
        $this->assertSame('test-token', $tiktok->tracking_token);
        $this->assertSame('TRACK-TEST', $tiktok->tracking_test_code);
    }

    public function test_edit_preserves_the_hidden_same_provider_token_and_clears_it_on_switch_to_gtm(): void
    {
        $domain = $this->authenticateOperator();
        $channel = PromotionChannel::query()->create([
            'promotion_domain_id' => $domain->id, 'name' => 'Meta test', 'tracking_type' => 'facebook', 'tracking_id' => '123456',
            'tracking_token' => 'stored-secret', 'tracking_test_code' => 'TRACK-TEST',
        ]);
        $edit = TestAction::make('edit')->table($channel);

        Livewire::test(ManagePromotionChannels::class)->mountAction($edit)->assertSchemaStateSet(['tracking_token' => null])
            ->fillForm(['name' => 'Renamed', 'tracking_test_code' => ''])->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('stored-secret', $channel->fresh()->tracking_token);
        $this->assertNull($channel->fresh()->tracking_test_code);

        $page = Livewire::test(ManagePromotionChannels::class);
        $page->callAction($edit, data: ['tracking_type' => 'tiktok', 'tracking_id' => 'TESTPIXEL1'])
            ->assertHasActionErrors(['tracking_token']);
        $page->unmountAction();
        $channel->update(['tracking_test_code' => 'TRACK-TEST']);
        $page->callAction($edit, data: ['tracking_type' => 'gtm', 'tracking_id' => 'GTM-TEST', 'tracking_test_code' => 'HIDDEN-TEST'])
            ->assertHasNoActionErrors();

        $this->assertNull($channel->fresh()->tracking_token);
        $this->assertNull($channel->fresh()->tracking_test_code);
        $this->assertSame('GTM-TEST', $channel->fresh()->tracking_id);
    }

    public function test_channel_delivery_records_render_status_without_the_payload(): void
    {
        $domain = $this->authenticateOperator();
        $channel = PromotionChannel::query()->create([
            'promotion_domain_id' => $domain->id, 'name' => 'Diagnostics test', 'tracking_type' => 'facebook', 'tracking_id' => '123456',
            'tracking_token' => 'stored-secret',
        ]);
        DB::table('promotion_events')->insert([
            'event_id' => str_repeat('a', 64), 'promotion_channel_id' => $channel->id, 'provider' => 'facebook',
            'event' => 'first_rental', 'destination' => '123456', 'state' => 'failed', 'attempts' => 6,
            'last_error' => 'http_401', 'payload' => 'private-payload', 'occurred_at' => now(), 'available_at' => now(),
        ]);

        $page = Livewire::test(ManagePromotionChannels::class)->mountAction(TestAction::make('trackingEvents')->table($channel));
        $record = $page->instance()->getMountedAction()->getModalContent()->render();
        $this->assertStringContainsString('首次出租', $record);
        $this->assertStringContainsString('HTTP 401', $record);
        $this->assertStringContainsString('Diagnostics test', $record);
        $this->assertStringContainsString('1 条回传记录', $record);
        $this->assertStringContainsString('尝试次数', $record);
        $this->assertStringContainsString('发送时间', $record);
        $this->assertStringNotContainsString('private-payload', $record);
        $this->assertStringNotContainsString('stored-secret', $record);
    }

    private function authenticateOperator(): PromotionDomain
    {
        $this->actingAs(Administrator::query()->create([
            'name' => 'Operator', 'email' => 'tracking@example.test', 'password' => 'test-password',
            'role' => 'operator',
        ]), 'admin');

        return PromotionDomain::query()->create(['host' => 'track.example.test', 'enabled' => true]);
    }
}
