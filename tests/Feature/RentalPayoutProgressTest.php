<?php

namespace Tests\Feature;

use App\Filament\Resources\RentalApplicationResource;
use App\Filament\Resources\RentalApplicationResource\Pages\ViewRentalPayoutProgress;
use App\Models\Administrator;
use App\Models\RentalApplication;
use App\Models\RentalProject;
use App\Models\User;
use App\Models\WalletEntry;
use App\Support\AdminAccess;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class RentalPayoutProgressTest extends TestCase
{
    use RefreshDatabase;

    public function test_payout_progress_shows_each_day_and_paused_dates_are_never_paid_later(): void
    {
        $first = CarbonImmutable::parse('2026-12-08 04:00:00', 'UTC');
        $this->travelTo($first);
        $member = User::factory()->create();
        $project = RentalProject::create(['name' => 'Project', 'daily_cents' => 100, 'days' => 30, 'application_fields' => []]);
        $application = RentalApplication::create([
            'user_id' => $member->id, 'rental_project_id' => $project->id, 'project_name' => $project->name,
            'cost_cents' => 0, 'daily_cents' => 100, 'days' => 30, 'terms_version' => 1, 'account_data' => [], 'application_fields' => [],
            'status' => 'active', 'approved_at' => $first->subDay(), 'next_payout_at' => $first, 'expires_at' => $first->addDays(29),
        ]);
        $operator = Administrator::create(['name' => 'Operator', 'username' => 'ops', 'password' => 'fixture-password', 'role' => AdminAccess::OPERATOR]);
        $this->actingAs($operator, 'admin');

        $this->artisan('rental:settle')->expectsOutput('1 payouts posted.')->assertSuccessful();
        $url = RentalApplicationResource::getUrl('payout-progress', ['record' => $application]);
        $this->get(RentalApplicationResource::getUrl())->assertOk()->assertSee($url)->assertSee('1 / 30');
        $page = $this->get($url)->assertOk()->assertSee('佣金发放进度')->assertSee('第 1 天，已发放');
        $this->assertSame(30, substr_count($page->getContent(), 'class="rental-progress-day"'));

        $this->travelTo($first->addHour());
        Livewire::test(ViewRentalPayoutProgress::class, ['record' => $application->id])->callAction('pauseCommission')->assertHasNoActionErrors();
        $this->assertNotNull($application->fresh()->commission_paused_at);
        $this->withToken($member->issueApiToken())->getJson('/api/v1/rentals/applications')
            ->assertOk()->assertJsonPath('data.0.commission_paused', true)->assertJsonPath('meta.active_daily_cents', 0)
            ->assertJsonPath('meta.status_counts.paused', 1)->assertJsonPath('meta.status_counts.active', 0);
        $this->getJson('/api/v1/rentals/applications?status=paused')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/rentals/applications?status=active')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/languages/es/pack')->assertOk()->assertJsonFragment(['rental.paused' => 'En pausa']);

        $this->travelTo($first->addDays(2));
        $this->artisan('rental:settle')->expectsOutput('0 payouts posted.')->expectsOutput('2 paused payout days skipped.')->assertSuccessful();
        $this->get($url)->assertOk()->assertSee('第 2 天，暂停未发放')->assertSee('第 3 天，暂停未发放');
        $this->assertSame([2, 3], $application->fresh()->skipped_payout_days);
        $this->assertSame(100, $member->fresh()->balance_cents);

        $readonly = Administrator::create(['name' => 'Finance', 'username' => 'finance', 'password' => 'fixture-password', 'role' => AdminAccess::FINANCE]);
        session()->forget('password_hash_admin');
        $this->actingAs($readonly, 'admin');
        $this->get($url)->assertOk()->assertDontSee('恢复佣金');
        session()->forget('password_hash_admin');
        $this->actingAs($operator, 'admin');
        Livewire::test(ViewRentalPayoutProgress::class, ['record' => $application->id])->callAction('resumeCommission')->assertHasNoActionErrors();
        $this->assertNull($application->fresh()->commission_paused_at);
        $this->getJson('/api/v1/rentals/applications?status=active')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.commission_paused', false)->assertJsonPath('meta.status_counts.paused', 0);

        $this->travelTo($first->addDays(3));
        $this->artisan('rental:settle')->expectsOutput('1 payouts posted.')->assertSuccessful();
        $this->artisan('rental:settle')->expectsOutput('0 payouts posted.')->assertSuccessful();
        $this->assertSame(["{$application->id}:1", "{$application->id}:4"], WalletEntry::where('type', 'rental')->orderBy('id')->pluck('reference')->all());
        $this->assertSame(200, $member->fresh()->balance_cents);

        $this->travelTo($first->addDays(29));
        $this->artisan('rental:settle')->expectsOutput('26 payouts posted.')->assertSuccessful();
        $application->refresh();
        $this->assertSame('expired', $application->status);
        $this->assertSame(28, $application->paid_days);
        $this->assertSame(30, $application->processedPayoutDays());
        $this->assertSame(2800, $member->fresh()->balance_cents);
        $this->assertNull($application->next_payout_at);
    }
}
