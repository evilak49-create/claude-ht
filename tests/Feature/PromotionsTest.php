<?php

namespace Tests\Feature;

use App\Filament\Resources\AgentContests\Pages\CreateAgentContest;
use App\Filament\Resources\AgentContests\Pages\EditAgentContest;
use App\Filament\Resources\AgentContests\Pages\ListAgentContests;
use App\Filament\Resources\AgentContests\Pages\ViewAgentContest;
use App\Filament\Resources\GoldenEggRoundResource\Pages\ListGoldenEggRounds;
use App\Filament\Resources\InvitationTiers\Pages\CreateInvitationTier;
use App\Filament\Resources\InvitationTiers\Pages\CreatePurchaseInvitationTier;
use App\Filament\Resources\InvitationTiers\Pages\ListInvitationTiers;
use App\Filament\Resources\InvitationTiers\Pages\ListPurchaseInvitationTiers;
use App\Models\Administrator;
use App\Models\AgentContest;
use App\Models\GoldenEggRound;
use App\Models\InvitationTier;
use App\Models\PromotionDomain;
use App\Models\PromotionSetting;
use App\Models\User;
use App\Services\AgentContests;
use App\Services\Promotions;
use App\Services\Wallet;
use App\Support\AdminAccess;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class PromotionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_requires_member_login(): void
    {
        $this->getJson('/api/v1/team?level=2')->assertUnauthorized();
    }

    public function test_invite_tasks_include_read_only_activity_previews(): void
    {
        $member = $this->member('13800001234');
        $this->withToken($member->issueApiToken());
        $this->getJson('/api/v1/activities/invite-tasks')->assertOk()
            ->assertJsonPath('data.overview.agent_contest.status', 'unconfigured')
            ->assertJsonPath('data.overview.egg_chances', 2)
            ->assertJsonPath('data.overview.egg_target_cents', (int) PromotionSetting::current()->egg_target_cents);
        $this->assertDatabaseCount('golden_egg_rounds', 0);

        AgentContest::create([
            'number' => 'Activity-1', 'starts_at' => now()->subHour(), 'ends_at' => now()->addHour(),
            'next_starts_at' => now()->addDay(), 'prize_cents' => 154300,
        ]);
        app(Promotions::class)->registered($this->member('13800001235', $member));
        $activeTarget = (int) PromotionSetting::current()->egg_target_cents;
        PromotionSetting::current()->update(['egg_target_cents' => $activeTarget + 100]);

        $this->getJson('/api/v1/activities/invite-tasks')->assertOk()
            ->assertJsonPath('data.overview.agent_contest.status', 'active')
            ->assertJsonPath('data.overview.agent_contest.contest.number', 'Activity-1')
            ->assertJsonPath('data.overview.agent_contest.contest.prize_cents', 154300)
            ->assertJsonPath('data.overview.egg_chances', 3)
            ->assertJsonPath('data.overview.egg_target_cents', $activeTarget);
        $this->assertDatabaseCount('golden_egg_rounds', 1);
    }

    public function test_egg_round_uses_a_fresh_chance_to_award_the_last_cent(): void
    {
        $inviter = $this->member('13800001234');
        $this->withToken($inviter->issueApiToken());

        $this->getJson('/api/v1/activities/golden-egg')->assertOk();
        DB::table('golden_egg_rounds')->where('user_id', $inviter->id)->update([
            'progress_cents' => 998,
            'chances' => 0,
        ]);

        $this->postJson('/api/v1/activities/golden-egg/smash', ['request_id' => 'first-smash'])
            ->assertOk()->assertJsonPath('data.awarded_cents', 1)
            ->assertJsonPath('data.credited_cents', 0)
            ->assertJsonPath('data.round.progress_cents', 999)
            ->assertJsonPath('data.round.chances', 0);
        $this->postJson('/api/v1/activities/golden-egg/smash', ['request_id' => 'no-chance'])
            ->assertUnprocessable();

        $friend = $this->member('13800001235', $inviter);
        app(Promotions::class)->registered($friend);
        app(Promotions::class)->registered($friend);
        $this->postJson('/api/v1/activities/golden-egg/smash', ['request_id' => 'last-smash'])
            ->assertOk()->assertJsonPath('data.completed_round.progress_cents', 1000)
            ->assertJsonPath('data.credited_cents', 1000)
            ->assertJsonPath('data.round.chances', 1)
            ->assertJsonPath('data.round.progress_cents', 0);
        $this->postJson('/api/v1/activities/golden-egg/smash', ['request_id' => 'last-smash'])
            ->assertOk()->assertJsonPath('data.credited_cents', 1000);
        $this->assertSame(1000, $inviter->refresh()->balance_cents);
    }

    public function test_egg_has_a_free_first_smash_per_round_and_one_daily_smash_at_singapore_midnight(): void
    {
        $this->travelTo(now()->parse('2026-12-05T15:59:59Z'));
        $member = $this->member('13800001234');
        $this->withToken($member->issueApiToken());
        PromotionSetting::current()->update([
            'egg_target_cents' => 1000, 'egg_first_bps' => 10000, 'egg_first_max_bps' => 10000,
            'egg_later_min_bps' => 10000, 'egg_later_max_bps' => 10000,
        ]);
        $this->getJson('/api/v1/activities/golden-egg')->assertOk()->assertJsonPath('data.round.chances', 2);
        $this->postJson('/api/v1/activities/golden-egg/smash', ['request_id' => 'round-free'])
            ->assertOk()->assertJsonPath('data.awarded_cents', 999)->assertJsonPath('data.round.chances', 1);
        $this->postJson('/api/v1/activities/golden-egg/smash', ['request_id' => 'daily-free'])
            ->assertOk()->assertJsonPath('data.credited_cents', 1000)->assertJsonPath('data.round.chances', 1);
        $this->postJson('/api/v1/activities/golden-egg/smash', ['request_id' => 'daily-free'])
            ->assertOk()->assertJsonPath('data.round.chances', 1);
        $this->postJson('/api/v1/activities/golden-egg/smash', ['request_id' => 'next-round-free'])
            ->assertOk()->assertJsonPath('data.credited_cents', 0)->assertJsonPath('data.round.chances', 0);
        $this->postJson('/api/v1/activities/golden-egg/smash', ['request_id' => 'no-free-left'])->assertUnprocessable();

        $this->travel(1)->seconds();
        $this->getJson('/api/v1/activities/invite-tasks')->assertOk()->assertJsonPath('data.overview.egg_chances', 1);
        $this->postJson('/api/v1/activities/golden-egg/smash', ['request_id' => 'new-day-free'])
            ->assertOk()->assertJsonPath('data.credited_cents', 1000)->assertJsonPath('data.round.chances', 1);
        $this->assertSame('2026-12-06', $member->refresh()->golden_egg_daily_used_on);
        $this->assertSame(2000, $member->balance_cents);
    }

    public function test_egg_ranges_are_snapshotted_when_a_round_opens(): void
    {
        $inviter = $this->member('13800001234');
        $this->withToken($inviter->issueApiToken());
        $settings = PromotionSetting::current();
        $settings->update([
            'egg_target_cents' => 1000, 'egg_first_bps' => 8000, 'egg_first_max_bps' => 8000,
            'egg_later_min_bps' => 10000, 'egg_later_max_bps' => 10000,
        ]);
        $this->getJson('/api/v1/activities/golden-egg')->assertOk();
        $settings->update([
            'egg_target_cents' => 2000, 'egg_first_bps' => 5000, 'egg_first_max_bps' => 5000,
        ]);
        $promotions = app(Promotions::class);
        $promotions->registered($this->member('13800001235', $inviter));
        $promotions->registered($this->member('13800001236', $inviter));
        $this->postJson('/api/v1/activities/golden-egg/smash', ['request_id' => 'first-in-round'])
            ->assertOk()->assertJsonPath('data.awarded_cents', 800)->assertJsonPath('data.round.chances', 3);
        $this->postJson('/api/v1/activities/golden-egg/smash', ['request_id' => 'second-in-round'])
            ->assertOk()->assertJsonPath('data.awarded_cents', 200)->assertJsonPath('data.credited_cents', 1000)
            ->assertJsonPath('data.round.target_cents', 2000);
        $promotions->registered($this->member('13800001237', $inviter));
        $this->postJson('/api/v1/activities/golden-egg/smash', ['request_id' => 'first-in-next-round'])
            ->assertOk()->assertJsonPath('data.awarded_cents', 1000);
    }

    public function test_member_invite_links_use_enabled_promotion_domains_and_fall_back_to_the_frontend_url(): void
    {
        config(['member.frontend_url' => 'https://main.example.test/']);
        $member = $this->member('13800001234');
        $first = PromotionDomain::create(['host' => 'first.example.test', 'enabled' => true]);
        $second = PromotionDomain::create(['host' => 'second.example.test', 'enabled' => true]);
        PromotionDomain::create(['host' => 'disabled.example.test', 'enabled' => false]);

        $suffix = '/?invite='.$member->invite_code;
        $this->withToken($member->issueApiToken());
        foreach (['/me', '/activities/invite-tasks', '/activities/golden-egg'] as $path) {
            $url = $this->getJson('/api/v1'.$path)->assertOk()->json('data.invite_url');
            $this->assertContains($url, ['https://first.example.test'.$suffix, 'https://second.example.test'.$suffix]);
        }

        $first->update(['enabled' => false]);
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.invite_url', 'https://second.example.test'.$suffix);

        $second->update(['enabled' => false]);
        $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.invite_url', 'https://main.example.test'.$suffix);
    }

    public function test_invite_tasks_have_independent_tiers_and_do_not_carry_over(): void
    {
        $inviter = $this->member('13800001234');
        $first = $this->member('13800001235', $inviter);
        $second = $this->member('13800001236', $inviter);
        $third = $this->member('13800001237', $inviter);
        $rental = InvitationTier::create(['kind' => 'rental', 'position' => 1, 'target' => 1, 'reward_cents' => 1000]);
        InvitationTier::create(['kind' => 'rental', 'position' => 2, 'target' => 2, 'reward_cents' => 2000]);
        InvitationTier::create(['kind' => 'investment', 'position' => 1, 'target' => 2, 'reward_cents' => 1500]);
        $promotions = app(Promotions::class);
        $promotions->inviteQualified($first, 'rental');
        $promotions->inviteQualified($second, 'rental');
        $promotions->inviteQualified($second, 'investment');

        $this->withToken($inviter->issueApiToken())
            ->postJson('/api/v1/activities/invite-tasks/rental/claim', ['tier_id' => $rental->id])
            ->assertOk()->assertJsonPath('data.credited_cents', 1000)
            ->assertJsonPath('data.tasks.rental.progress', 0)
            ->assertJsonPath('data.tasks.rental.total_tiers', 2)
            ->assertJsonMissingPath('data.tasks.investment');
        $promotions->inviteQualified($third, 'rental');
        $this->getJson('/api/v1/activities/invite-tasks')->assertOk()
            ->assertJsonPath('data.rental.progress', 1)
            ->assertJsonPath('data.rental.total_tiers', 2)
            ->assertJsonPath('data.invite_url', $inviter->inviteUrl());
        $this->postJson('/api/v1/activities/invite-tasks/rental/claim', ['tier_id' => $rental->id])
            ->assertOk()->assertJsonPath('data.credited_cents', 1000);
        $this->assertSame(1000, $inviter->refresh()->balance_cents);
    }

    public function test_team_claims_all_levels_without_changing_members_cumulative_commission(): void
    {
        $parent = $this->member('13800001234');
        $child = $this->member('13800001235', $parent);
        $grandchild = $this->member('13800001236', $child);
        $greatGrandchild = $this->member('13800001237', $grandchild);
        PromotionSetting::query()->firstOrFail()->update([
            'level_one_bps' => 800,
            'level_two_bps' => 300,
            'level_three_bps' => 100,
        ]);
        $wallet = app(Wallet::class);
        $promotions = app(Promotions::class);
        foreach ([$child, $grandchild, $greatGrandchild] as $member) {
            $entry = $wallet->credit($member->id, 10000, 'rental', 'test');
            $promotions->accrueCommission($entry);
            $promotions->accrueCommission($entry);
        }
        $this->withToken($parent->issueApiToken())->getJson('/api/v1/team?level=2')
            ->assertOk()->assertJsonPath('data.total_members', 3)
            ->assertJsonPath('data.claimable_cents', 1200)
            ->assertJsonPath('data.members.0.phone', '138****1236')
            ->assertJsonPath('data.members.0.commission_cents', 300);
        $this->postJson('/api/v1/team/commission/claim', ['request_id' => 'commission-claim'])
            ->assertOk()->assertJsonPath('data.credited_cents', 1200)->assertJsonPath('data.claimable_cents', 0);
        $this->getJson('/api/v1/team?level=2')->assertOk()
            ->assertJsonPath('data.members.0.commission_cents', 300);
    }

    public function test_contest_rounds_conserve_prize_cents(): void
    {
        $contest = new AgentContest(['prize_cents' => 103]);

        $this->assertSame(103, array_sum($contest->prizes()));
    }

    public function test_team_level_totals_include_members_on_other_pages_and_count_activation_once(): void
    {
        $parent = $this->member('13800001234');
        $child = $this->member('13800001235', $parent);
        User::factory()->count(30)->create(['inviter_id' => $parent->id]);
        $grandchild = $this->member('13800001236', $child);
        $greatGrandchild = $this->member('13800001237', $grandchild);

        $rentalProject = DB::table('rental_projects')->insertGetId([
            'name' => 'Test rental', 'daily_cents' => 100, 'days' => 5, 'application_fields' => '[]',
        ]);
        $rental = [
            'rental_project_id' => $rentalProject,
            'project_name' => 'Test rental',
            'cost_cents' => 0,
            'daily_cents' => 100,
            'days' => 5,
            'account_data' => '{}',
            'application_fields' => '[]',
            'terms_version' => 1,
            'status' => 'active',
            'expires_at' => now()->addDay(),
        ];
        DB::table('rental_applications')->insert([
            ['user_id' => $child->id, ...$rental],
            ['user_id' => $child->id, ...$rental],
            ['user_id' => $greatGrandchild->id, ...$rental, 'expires_at' => now()->subMinute()],
        ]);
        $investmentProject = DB::table('investment_projects')->insertGetId([
            'name' => 'Test investment', 'price_cents' => 1000, 'daily_cents' => 100, 'days' => 5,
        ]);
        $order = [
            'investment_project_id' => $investmentProject,
            'project_name' => 'Test investment',
            'price_cents' => 1000,
            'daily_cents' => 100,
            'shares' => 1,
            'days' => 5,
            'status' => 'active',
        ];
        DB::table('investment_orders')->insert([
            ['user_id' => $child->id, ...$order],
            ['user_id' => $grandchild->id, ...$order],
        ]);

        $expected = [1 => ['total_members' => 31, 'active_members' => 1], 2 => ['total_members' => 1, 'active_members' => 0], 3 => ['total_members' => 1, 'active_members' => 0]];
        $firstPage = $this->withToken($parent->issueApiToken())->getJson('/api/v1/team?level=1')
            ->assertOk()->assertJsonCount(30, 'data.members')
            ->assertJsonPath('data.total_members', 33)->assertJsonPath('data.level_totals', $expected);
        $this->assertNotContains(true, array_column($firstPage->json('data.members'), 'active'));
        $this->getJson('/api/v1/team?level=1&page=2')->assertOk()
            ->assertJsonPath('data.level_totals', $expected)->assertJsonPath('data.members.0.active', true);
        $this->getJson('/api/v1/team?level=2')->assertOk()
            ->assertJsonPath('data.level_totals', $expected)->assertJsonPath('data.members.0.active', false);
        $this->getJson('/api/v1/team?level=3')->assertOk()
            ->assertJsonPath('data.level_totals', $expected)->assertJsonPath('data.members.0.active', false);
    }

    public function test_contest_uses_cutoff_rentals_then_freezes_prizes(): void
    {
        $this->travelTo(now()->startOfDay());
        $start = now()->subWeek();
        $end = now()->addHour();
        $next = now()->addDay();
        $contest = AgentContest::create([
            'number' => '2026-W49',
            'starts_at' => $start,
            'ends_at' => $end,
            'next_starts_at' => $next,
            'prize_cents' => 100000,
            'first_filler_phone' => '136****0001',
            'second_filler_phone' => '136****0002',
            'third_filler_phone' => '136****0003',
        ]);
        $earlyAgent = $this->member('13800001234');
        $laterAgent = $this->member('13800001235');
        $noScoreAgent = $this->member('13800001236');
        $earlyAgent->forceFill(['created_at' => $start->copy()->subYear()])->save();
        $laterAgent->forceFill(['created_at' => $start->copy()->subMonth()])->save();
        $earlyFriend = $this->member('13800001237', $earlyAgent);
        $laterFriend = $this->member('13800001238', $laterAgent);
        $noScoreFriend = $this->member('13800001239', $noScoreAgent);
        $projectId = DB::table('rental_projects')->insertGetId([
            'name' => 'Test rental', 'daily_cents' => 100, 'days' => 5, 'application_fields' => '[]',
        ]);
        $rental = [
            'rental_project_id' => $projectId,
            'project_name' => 'Test rental',
            'cost_cents' => 0,
            'daily_cents' => 100,
            'days' => 5,
            'account_data' => '{}',
            'application_fields' => '[]',
            'terms_version' => 1,
            'status' => 'active',
            'approved_at' => now(),
            'expires_at' => $next,
        ];
        DB::table('rental_applications')->insert([
            ['user_id' => $earlyFriend->id, ...$rental],
            ['user_id' => $earlyFriend->id, ...$rental],
            ['user_id' => $laterFriend->id, ...$rental],
            ['user_id' => $noScoreFriend->id, ...$rental, 'expires_at' => $end],
        ]);

        $this->withToken($earlyAgent->issueApiToken())->getJson('/api/v1/activities/agent-contest')->assertOk()
            ->assertJsonPath('data.status', 'active')->assertJsonPath('data.my_rank.rank', 1)
            ->assertJsonPath('data.my_rank.activated_count', 1);
        $this->travelTo($end);
        $this->getJson('/api/v1/activities/agent-contest')->assertOk()
            ->assertJsonPath('data.status', 'confirming')->assertJsonPath('data.rankings', []);
        $this->artisan('promotions:settle-contests')->assertSuccessful();
        $this->artisan('promotions:settle-contests')->assertSuccessful();
        $this->getJson("/api/v1/activities/agent-contest/{$contest->id}")->assertOk()
            ->assertJsonPath('data.rankings.2.phone', '136****0003')
            ->assertJsonPath('data.rankings.2.prize_cents', 20000)
            ->assertJsonPath('data.my_rank.claim_status', 'claimable');
        $this->postJson("/api/v1/activities/agent-contest/{$contest->id}/claim")
            ->assertOk()->assertJsonPath('data.credited_cents', 50000);
        $this->postJson("/api/v1/activities/agent-contest/{$contest->id}/claim")
            ->assertOk()->assertJsonPath('data.credited_cents', 50000);
        $this->assertSame(50000, $earlyAgent->refresh()->balance_cents);
        $this->travelTo($next);
        $this->withToken($laterAgent->issueApiToken())->getJson("/api/v1/activities/agent-contest/{$contest->id}")
            ->assertOk()->assertJsonPath('data.my_rank.claim_status', 'expired');
        $this->postJson("/api/v1/activities/agent-contest/{$contest->id}/claim")->assertUnprocessable();
    }

    public function test_filament_can_open_promotion_management_pages(): void
    {
        $admin = Administrator::query()->create([
            'name' => 'Promotion Operator',
            'email' => 'promotions@example.test',
            'password' => 'unused-password',
        ]);
        $this->actingAs($admin, 'admin');
        foreach (['agent-contests', 'agent-contests/create', 'promotion-settings', 'golden-egg-rounds', 'invitation-tiers', 'invitation-tiers/create', 'purchase-invitation-tiers', 'purchase-invitation-tiers/create'] as $path) {
            $this->get("/admin/{$path}")->assertOk();
        }

        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Livewire::test(CreateInvitationTier::class)->fillForm([
            'target' => 3,
            'reward_cents' => 10,
        ])->call('create')->assertHasNoFormErrors();
        $this->assertDatabaseHas('invitation_tiers', [
            'kind' => 'rental',
            'position' => 1,
            'target' => 3,
            'reward_cents' => 1000,
        ]);
        Livewire::test(CreatePurchaseInvitationTier::class)->fillForm([
            'target' => 2,
            'reward_cents' => 25,
        ])->call('create')->assertHasNoFormErrors();
        $this->assertDatabaseHas('invitation_tiers', ['kind' => 'purchase', 'position' => 1, 'target' => 2, 'reward_cents' => 2500]);
        $this->get('/admin/purchase-invitation-tiers')->assertOk();

        $inviter = $this->member('13800005555');
        $friend = $this->member('13800005556', $inviter);
        $promotions = app(Promotions::class);
        $promotions->registered($friend);
        $promotions->smash($inviter, 'admin-round-fixture');
        $round = GoldenEggRound::query()->where('user_id', $inviter->id)->sole();
        $this->get('/admin/golden-egg-rounds')->assertOk();
        $inviteList = Livewire::test(ListGoldenEggRounds::class)->call('callTableColumnAction', 'invitees_count', (string) $round->id);
        $this->assertSame('invitees', $inviteList->instance()->getMountedAction()?->getName());
        $inviteContent = $inviteList->instance()->getMountedAction()->getModalContent()->render();
        $this->assertStringContainsString($friend->phone, $inviteContent);
        $this->assertStringContainsString('/admin/members/'.$friend->id.'"', $inviteContent);
        $this->assertStringContainsString('1 位好友', $inviteContent);
        $this->assertStringContainsString('注册时间（UTC+8）', $inviteContent);
        $smashList = Livewire::test(ListGoldenEggRounds::class)->mountAction(TestAction::make('smashes')->table($round));
        $smashContent = $smashList->instance()->getMountedAction()->getModalContent()->render();
        $this->assertStringContainsString('USD 9.00', $smashContent);
        $this->assertStringContainsString('1 次砸蛋', $smashContent);
        $this->assertStringContainsString('奖励流水 ID', $smashContent);
        $this->assertStringContainsString('/admin/members/'.$inviter->id.'"', $smashContent);
        $this->assertStringContainsString('实际入账', $smashContent);
        Livewire::test(CreateAgentContest::class)->fillForm([
            'number' => '50',
            'starts_at' => now()->addDay()->format('Y-m-d H:i:s'),
            'ends_at' => now()->addDays(7)->format('Y-m-d H:i:s'),
            'prize_cents' => 1000,
        ])->call('create')->assertHasNoFormErrors();
        $contest = AgentContest::query()->where('number', '50')->firstOrFail();
        $this->assertSame(100000, $contest->prize_cents);
        $this->get("/admin/agent-contests/{$contest->id}")->assertOk();
        Livewire::test(EditAgentContest::class, ['record' => $contest->id])->fillForm([
            'prize_cents' => 2000,
        ])->call('save')->assertHasNoFormErrors();
        $this->assertSame(200000, $contest->refresh()->prize_cents);
    }

    public function test_invitation_progress_dialogs_show_claimed_and_pending_members(): void
    {
        $this->actingAs(Administrator::query()->create([
            'name' => 'Admin', 'email' => 'invitation@example.test', 'password' => 'test-password',
        ]), 'admin');
        $claimed = $this->member('13800007822');
        $pending = $this->member('13800007823');
        $friend = $this->member('13800007824', $pending);

        foreach (['rental' => ListInvitationTiers::class, 'purchase' => ListPurchaseInvitationTiers::class] as $kind => $list) {
            $tier = InvitationTier::query()->create(['kind' => $kind, 'position' => 1, 'target' => 1, 'reward_cents' => 1250]);
            $openDialog = fn () => Livewire::test($list)->mountAction(TestAction::make('progress')->table($tier))
                ->instance()->getMountedAction()->getModalContent()->render();
            $this->assertStringContainsString('本档暂无达标会员', $openDialog());

            DB::table('invitation_qualifications')->insert([
                'kind' => $kind, 'inviter_id' => $pending->id, 'invitee_id' => $friend->id, 'qualified_at' => now(),
            ]);
            DB::table('invitation_claims')->insert([
                'kind' => $kind, 'user_id' => $claimed->id, 'tier_id' => $tier->id, 'tier_position' => 1,
                'last_qualification_id' => 0, 'credited_cents' => 1250, 'created_at' => '2026-12-06 07:15:00',
            ]);
            $content = $openDialog();

            foreach ([$claimed->phone, $pending->phone, '已领取', '待领取', '2 位达标会员', 'USD 12.50', '2026-12-06 15:15:00'] as $value) {
                $this->assertStringContainsString($value, $content);
            }
        }
    }

    public function test_egg_rounds_menu_contains_one_entry_and_the_header_action_edits_configuration(): void
    {
        $admin = Administrator::query()->create([
            'name' => 'Egg Administrator', 'email' => 'egg-admin@example.test', 'password' => 'unused-password',
        ]);
        $this->actingAs($admin, 'admin');
        $response = $this->get('/admin/golden-egg-rounds')->assertOk();
        preg_match('/id="admin-pro-layout-data" hidden data-layout="([^"]+)"/', $response->getContent(), $matches);
        $layout = json_decode(html_entity_decode($matches[1] ?? '', ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
        $activities = collect($layout['groups'])->firstWhere('label', '活动管理');
        $labels = collect($activities['items'])->pluck('label')->filter(fn (string $label) => str_contains($label, '砸金蛋'));
        $this->assertSame(['砸金蛋'], $labels->values()->all());

        $data = [
            'egg_target_cents' => 120.50,
            'egg_first_bps' => 12.0, 'egg_first_max_bps' => 10.0,
            'egg_later_min_bps' => 4.0, 'egg_later_max_bps' => 5.0,
        ];
        $list = Livewire::test(ListGoldenEggRounds::class);
        $list->assertActionVisible('configure')->callAction('configure', data: $data)
            ->assertHasActionErrors(['egg_first_max_bps' => 'gte']);
        $data['egg_first_max_bps'] = 18.5;
        Livewire::test(ListGoldenEggRounds::class)->callAction('configure', data: $data)->assertHasNoActionErrors();
        $this->assertDatabaseHas('promotion_settings', [
            'id' => 1, 'egg_target_cents' => 12050, 'egg_first_bps' => 1200, 'egg_first_max_bps' => 1850,
            'egg_later_min_bps' => 400, 'egg_later_max_bps' => 500,
        ]);
    }

    public function test_finance_can_read_egg_rounds_but_cannot_open_configuration(): void
    {
        $finance = Administrator::query()->create([
            'name' => 'Egg Viewer', 'email' => 'egg-finance@example.test', 'password' => 'unused-password',
            'role' => AdminAccess::FINANCE,
        ]);
        $this->actingAs($finance, 'admin')->get('/admin/golden-egg-rounds')->assertOk();

        Livewire::test(ListGoldenEggRounds::class)->assertActionHidden('configure')->mountAction('configure')
            ->assertActionNotMounted('configure');
    }


    public function test_agent_contest_header_opens_virtual_configuration_for_the_selected_period(): void
    {
        $admin = Administrator::query()->create([
            'name' => 'Contest Administrator', 'email' => 'contest-admin@example.test', 'password' => 'unused-password',
        ]);
        $contest = app(AgentContests::class)->saveConfiguration([
            'number' => '55', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2), 'prize_cents' => 10000,
            'first_prize_bps' => 5000, 'second_prize_bps' => 3000, 'third_prize_bps' => 2000,
        ]);
        $this->actingAs($admin, 'admin');
        $response = $this->get('/admin/agent-contests')->assertOk();
        preg_match('/id="admin-pro-layout-data" hidden data-layout="([^"]+)"/', $response->getContent(), $matches);
        $layout = json_decode(html_entity_decode($matches[1] ?? '', ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
        $activities = collect($layout['groups'])->firstWhere('label', '活动管理');
        $labels = collect($activities['items'])->pluck('label')
            ->filter(fn (string $label) => str_contains($label, '代理争霸') || str_contains($label, '虚拟'));
        $this->assertSame(['代理争霸'], $labels->values()->all());

        $url = url("/admin/agent-contests/{$contest->id}").'?relation=1';
        Livewire::test(ListAgentContests::class)->assertActionVisible('virtualConfiguration')
            ->callAction('virtualConfiguration', data: ['contest_id' => $contest->id])
            ->assertHasNoActionErrors()->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('虚拟参赛配置');
        Livewire::withQueryParams(['relation' => '1'])->test(ViewAgentContest::class, ['record' => $contest->id])
            ->assertSet('activeRelationManager', '1');
    }

    public function test_finance_can_list_contests_but_cannot_open_the_virtual_configuration_action(): void
    {
        $finance = Administrator::query()->create([
            'name' => 'Contest Viewer', 'email' => 'contest-finance@example.test', 'password' => 'unused-password',
            'role' => AdminAccess::FINANCE,
        ]);
        $this->actingAs($finance, 'admin')->get('/admin/agent-contests')->assertOk();
        Livewire::test(ListAgentContests::class)->assertActionHidden('virtualConfiguration');
    }


    public function test_sequential_contest_claim_window_and_virtual_rank_are_derived_from_saved_configuration(): void
    {
        $this->travelTo(now()->startOfDay());
        $service = app(AgentContests::class);
        $configuration = [
            'number' => '1', 'starts_at' => now()->addHour()->toDateTimeString(), 'ends_at' => now()->addHours(4)->toDateTimeString(),
            'prize_cents' => 101, 'first_prize_bps' => 6000, 'second_prize_bps' => 3000, 'third_prize_bps' => 1000,
        ];
        $contest = $service->saveConfiguration($configuration);
        $entry = $service->saveVirtualEntry($contest, [
            'phone' => '138****0000', 'initial_count' => 5, 'increment_base' => 2, 'enabled' => true,
        ]);
        $member = $this->member('13800001230');
        $this->withToken($member->issueApiToken());
        $this->travelTo($contest->starts_at->addHours(2));
        $this->artisan('promotions:settle-contests')->assertSuccessful();
        $entry->refresh();
        $this->assertContains($entry->current_count, [5, 7, 9, 11]);
        $this->assertEquals($contest->starts_at->addHours(2), $entry->last_updated_at);
        $this->getJson("/api/v1/activities/agent-contest/{$contest->id}")->assertOk()
            ->assertJsonPath('data.rankings.0.phone', '138****0000')->assertJsonPath('data.rankings.0.prize_cents', 61);
        $this->travelTo($contest->ends_at);
        $this->assertTrue($service->settle($contest->id));
        $this->getJson("/api/v1/activities/agent-contest/{$contest->id}")->assertOk()
            ->assertJsonPath('data.status', 'settled')->assertJsonPath('data.contest.next_starts_at', null);
        $this->postJson("/api/v1/activities/agent-contest/{$contest->id}/claim")->assertUnprocessable();

        $next = $service->saveConfiguration([
            ...$configuration, 'number' => '2', 'starts_at' => now()->addHour()->toDateTimeString(),
            'ends_at' => now()->addHours(2)->toDateTimeString(),
        ]);
        $this->getJson("/api/v1/activities/agent-contest/{$contest->id}")->assertOk()
            ->assertJsonPath('data.contest.next_starts_at', $next->starts_at->toISOString());
        $this->travelTo($next->starts_at);
        $this->getJson("/api/v1/activities/agent-contest/{$contest->id}")->assertOk()->assertJsonPath('data.status', 'closed');
    }

    private function member(string $phone, ?User $inviter = null): User
    {
        return User::factory()->create([
            'phone' => $phone,
            'inviter_id' => $inviter?->id,
            'invite_code' => $phone,
        ]);
    }
}
