<?php

namespace Tests\Feature;

use App\Services\AdminOverview;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminOverviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_is_bucketed_by_singapore_day(): void
    {
        $at = CarbonImmutable::parse('2026-12-05 04:00:00 UTC');
        foreach (['2026-12-04 15:59:59', '2026-12-04 16:00:00'] as $i => $timestamp) {
            DB::table('users')->insert([
                'name' => 'Member '.$i,
                'email' => "member{$i}@example.test",
                'password' => bcrypt('passphrase'),
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);
        }

        $overview = (new AdminOverview)->summarize($at);
        $this->assertSame(['today' => 1, 'yesterday' => 1, 'total' => 2], $overview['registrations']);
        $this->assertSame(['rentals' => 0, 'withdrawals' => 0], $overview['pending']);

        $trend = (new AdminOverview)->trend($at);
        $this->assertCount(7, $trend);
        $this->assertSame(['day' => '12.04', 'values' => [1, 0, 0]], $trend[5]);
        $this->assertSame(['day' => '12.05', 'values' => [1, 0, 0]], $trend[6]);
    }
}
