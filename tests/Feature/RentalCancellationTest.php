<?php

namespace Tests\Feature;

use App\Models\Administrator;
use App\Models\RentalApplication;
use App\Models\RentalProject;
use App\Models\User;
use App\Services\RentalWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RentalCancellationTest extends TestCase
{
    use RefreshDatabase;

    public function test_cancelling_settles_all_due_dates_through_cutoff_and_no_future_dates(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 5)->setTime(4, 0));
        $member = User::factory()->create();
        $administrator = Administrator::query()->create([
            'name' => 'Rental operator',
            'email' => 'rental@example.test',
            'password' => 'unused-password',
        ]);
        $project = RentalProject::query()->create([
            'name' => 'Project', 'daily_cents' => 100, 'days' => 30, 'application_fields' => [],
        ]);
        $record = RentalApplication::query()->create([
            'user_id' => $member->id, 'rental_project_id' => $project->id, 'project_name' => $project->name,
            'cost_cents' => 0, 'daily_cents' => 100, 'days' => 30,
            'account_data' => [], 'application_fields' => [], 'terms_version' => 1,
            'status' => 'active', 'approved_at' => now()->subDays(3),
            'next_payout_at' => now()->subDays(2), 'expires_at' => now()->addDays(27),
        ]);

        $workflow = app(RentalWorkflow::class);
        $workflow->cancel($record->id, $administrator->id);

        $record->refresh();
        $this->assertSame('cancelled', $record->status);
        $this->assertSame(3, $record->paid_days);
        $this->assertSame(300, $member->refresh()->balance_cents);
        $this->assertNull($record->next_payout_at);
        $this->assertFalse($workflow->settle($record));
    }
}
