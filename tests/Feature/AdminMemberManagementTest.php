<?php

namespace Tests\Feature;

use App\Filament\Pages\SweepFunds;
use App\Filament\Pages\SweepDetails;
use App\Filament\Resources\MemberResource;
use App\Filament\Resources\MemberResource\Pages\ListMembers;
use App\Filament\Resources\MemberResource\Pages\AdjustMemberBalance;
use App\Filament\Resources\WalletEntryResource\Pages\ListWalletEntries;
use App\Models\Administrator;
use App\Models\DepositMethod;
use App\Models\User;
use App\Models\WalletEntry;
use App\Services\Wallet;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Tables\Enums\FiltersLayout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class AdminMemberManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_wallet_entries_link_to_the_corresponding_member_only_when_viewable(): void
    {
        $this->signInAdministrator();
        $member = User::factory()->create(['phone' => '+6581234567']);
        $legacy = User::factory()->create(['name' => 'Legacy account', 'phone' => null]);
        foreach ([$member, $legacy] as $account) {
            WalletEntry::create([
                'user_id' => $account->id, 'type' => 'manual_adjustment', 'reference' => 'member-link-test',
                'amount_cents' => 100, 'balance_after_cents' => 100,
            ]);
        }

        $memberLink = 'href="'.MemberResource::getUrl('view', ['record' => $member]).'"';
        $legacyLink = 'href="'.MemberResource::getUrl('view', ['record' => $legacy]).'"';
        Livewire::test(ListWalletEntries::class)->assertSee($memberLink, false)->assertSee($legacyLink, false)
            ->searchTable($legacy->name)->assertSee($legacyLink, false)->assertDontSee($memberLink, false);

        Gate::before(fn ($admin, string $ability, array $arguments) => $ability === 'view' && ($arguments[0] ?? null) instanceof User ? false : null);
        Livewire::test(ListWalletEntries::class)->assertSee($member->phone)->assertSee($legacy->name)
            ->assertDontSee($memberLink, false)->assertDontSee($legacyLink, false);
        $this->get(MemberResource::getUrl('view', ['record' => $member]))->assertForbidden();
    }

    public function test_member_list_merges_the_account_and_shows_registration_origin(): void
    {
        $this->signInAdministrator();
        $member = User::factory()->create([
            'name' => 'Alternate member name', 'phone' => '+6581234567',
            'registration_ip' => '2001:db8::10', 'registration_country' => 'SG',
        ]);
        $legacy = User::factory()->create(['name' => 'Legacy member account', 'phone' => null]);
        User::factory()->create(['inviter_id' => $member->id, 'first_rental_at' => now()]);
        User::factory()->create(['inviter_id' => $member->id]);

        Livewire::test(ListMembers::class)
            ->assertSee('会员账号')
            ->assertSee('IP / 国家')
            ->assertSee('邀请人数 / 有效人数')
            ->assertSee($member->phone)
            ->assertSee('2001:db8::10 / 新加坡')
            ->assertSee('2 / 1')
            ->assertSee($legacy->name)
            ->assertDontSee($member->name)
            ->searchTable($member->phone)
            ->assertCanSeeTableRecords([$member])
            ->assertCanNotSeeTableRecords([$legacy]);

        $this->get(MemberResource::getUrl('view', ['record' => $member]))
            ->assertOk()->assertSee('注册国家')->assertSee('新加坡');
    }

    public function test_member_list_uses_a_collapsed_date_filter_with_utc_plus_eight_boundaries(): void
    {
        $this->signInAdministrator();
        $before = User::factory()->create(['created_at' => '2026-12-04 15:59:59']);
        $first = User::factory()->create(['created_at' => '2026-12-04 16:00:00']);
        $last = User::factory()->create(['created_at' => '2026-12-05 15:59:59']);
        $after = User::factory()->create(['created_at' => '2026-12-05 16:00:00']);

        $page = Livewire::test(ListMembers::class)
            ->assertSeeInOrder(['搜索会员编号或账号', '筛选'])
            ->filterTable('record_date', ['from' => '2026-12-05', 'until' => '2026-12-05'])
            ->assertCanSeeTableRecords([$first, $last])
            ->assertCanNotSeeTableRecords([$before, $after]);

        $this->assertSame(FiltersLayout::Dropdown, $page->instance()->getTable()->getFiltersLayout());
    }

    public function test_backoffice_resource_lists_have_a_collapsed_date_filter(): void
    {
        $this->signInAdministrator();

        foreach (Filament::getPanel('admin')->getResources() as $resource) {
            $index = $resource::getPages()['index'] ?? null;

            if ($index === null) {
                continue;
            }

            $page = Livewire::test($index->getPage())->assertSuccessful();
            $table = $page->instance()->getTable();
            $this->assertSame(FiltersLayout::Dropdown, $table->getFiltersLayout(), $resource);
            $dateFilter = collect($table->getFilters())->first(fn ($filter) => str_contains($filter->getLabel(), 'UTC+8'));
            $this->assertNotNull($dateFilter, $resource);
            $page->filterTable($dateFilter->getName(), ['from' => '2026-12-05', 'until' => '2026-12-05'])->assertSuccessful();
        }
    }

    public function test_sweep_preview_can_be_cancelled_without_creating_a_batch(): void
    {
        $this->signInAdministrator();
        DepositMethod::query()->firstOrCreate(['token' => 'USDT', 'network' => 'BEP20'], [
            'contract' => '0x'.str_repeat('a', 40), 'confirmations' => 2,
        ]);

        Livewire::test(SweepFunds::class)
            ->assertSeeInOrder(['归集概览', '待归集', '归集记录'])
            ->assertSee(SweepDetails::getUrl(['network' => 'BEP20', 'token' => 'USDT']));
        $this->get(SweepDetails::getUrl(['network' => 'BEP20', 'token' => 'USDT']))->assertOk()
            ->assertSee('关联流水合计')
            ->assertSee('转入地址')
            ->assertSee('手续费分发地址')
            ->assertSee('当前渠道没有可以发起归集的记录')
            ->assertDontSee('确认归集');

        $this->assertDatabaseCount('sweep_batches', 0);
    }

    public function test_sweep_batch_records_can_be_filtered_and_reset(): void
    {
        $administrator = $this->signInAdministrator();
        $matchingId = DB::table('sweep_batches')->insertGetId([
            'token' => 'USDT', 'network' => 'TRC20', 'destination' => 'test',
            'administrator_id' => $administrator->id, 'created_at' => '2026-12-04 16:00:00',
        ]);
        $outsideId = DB::table('sweep_batches')->insertGetId([
            'token' => 'USDT', 'network' => 'BEP20', 'destination' => 'test',
            'administrator_id' => $administrator->id, 'created_at' => '2026-12-05 16:00:00',
        ]);

        Livewire::test(SweepFunds::class)
            ->assertSeeInOrder(['查看批次 #'.$outsideId.' 明细', '查看批次 #'.$matchingId.' 明细'])
            ->set('batchFrom', '2026-12-05')
            ->set('batchUntil', '2026-12-05')
            ->call('filterBatches')
            ->assertHasNoErrors()
            ->assertSee('查看批次 #'.$matchingId.' 明细')
            ->assertDontSee('查看批次 #'.$outsideId.' 明细')
            ->call('resetBatchFilters')
            ->assertSee('查看批次 #'.$outsideId.' 明细');
    }

    public function test_sweep_batch_history_includes_older_pages(): void
    {
        $administrator = $this->signInAdministrator();
        $batch = [
            'token' => 'USDT', 'network' => 'TRC20', 'destination' => 'test',
            'administrator_id' => $administrator->id, 'created_at' => '2026-12-05 16:00:00',
        ];
        $oldest = DB::table('sweep_batches')->insertGetId($batch);
        DB::table('sweep_batches')->insert(array_fill(0, 30, $batch));

        Livewire::test(SweepFunds::class)
            ->assertDontSee('查看批次 #'.$oldest.' 明细')
            ->call('nextPage', 'batches')
            ->assertSee('查看批次 #'.$oldest.' 明细')
            ->call('resetBatchFilters')
            ->assertDontSee('查看批次 #'.$oldest.' 明细');
    }

    public function test_admin_edits_member_contact_details_and_revokes_sessions_when_login_phone_changes(): void
    {
        $this->signInAdministrator();
        $member = User::factory()->create(['phone' => '+6581234567', 'phone_country' => 'MY', 'telegram' => 'before']);
        $token = $member->issueApiToken();

        $editor = Livewire::test(ListMembers::class)
            ->mountAction(TestAction::make('edit')->table($member))
            ->assertSchemaStateSet(['telegram' => 'before', 'phone_country' => 'MY']);
        $countries = $editor->invade()->getMountedActionSchema()->getComponent('phone_country')->getOptions();
        $this->assertSame('马来西亚', $countries['MY']);
        $this->assertSame('新加坡', $countries['SG']);

        $editor->setActionData([
                'name' => 'Updated member',
                'phone' => '+6582345678',
                'phone_country' => 'SG',
                'telegram' => '@updated',
                'whatsapp' => '+6583456789',
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertDatabaseHas('users', [
            'id' => $member->id,
            'name' => 'Updated member',
            'phone' => '+6582345678',
            'phone_country' => 'SG',
            'telegram' => 'updated',
            'whatsapp' => '+6583456789',
            'balance_cents' => 0,
        ]);
        $this->withToken($token)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_admin_adjustments_are_idempotent_audited_and_cannot_overdraw(): void
    {
        $administrator = $this->signInAdministrator();
        $member = User::factory()->create(['phone' => '+6581234567']);
        app(Wallet::class)->credit($member->id, 500, 'deposit', 'opening');
        $form = ['operation_id' => (string) Str::uuid(), 'direction' => 'credit', 'amount' => '12.35', 'reason' => '<p><strong>人工补款</strong></p>'];

        Livewire::test(AdjustMemberBalance::class, ['record' => $member->id])->fillForm($form)->call('save')->assertHasNoErrors();
        Livewire::test(AdjustMemberBalance::class, ['record' => $member->id])->fillForm($form)->call('save')->assertHasNoErrors();
        $entry = WalletEntry::query()->where('type', 'manual_adjustment')->sole();
        $this->assertSame(1235, $entry->amount_cents);
        $this->assertSame(1735, $entry->balance_after_cents);
        $this->assertSame($administrator->id, $entry->metadata['administrator_id']);
        $this->assertSame('人工补款', $entry->metadata['reason']);

        Livewire::test(AdjustMemberBalance::class, ['record' => $member->id])->fillForm([
            'operation_id' => (string) Str::uuid(), 'direction' => 'debit', 'amount' => '17.36', 'reason' => '超额扣款',
        ])->call('save')->assertHasFormErrors(['amount']);
        $this->assertSame(1735, $member->fresh()->balance_cents);

        Livewire::test(AdjustMemberBalance::class, ['record' => $member->id])->fillForm([
            'operation_id' => (string) Str::uuid(), 'direction' => 'debit', 'amount' => '2.35', 'reason' => '人工扣款',
        ])->call('save')->assertHasNoErrors();
        $this->assertSame(1500, $member->fresh()->balance_cents);
        $this->assertDatabaseHas('wallet_entries', ['user_id' => $member->id, 'type' => 'manual_adjustment', 'amount_cents' => -235]);
    }

    private function signInAdministrator(): Administrator
    {
        $administrator = Administrator::query()->create([
            'name' => 'Operations', 'email' => 'ops@example.com', 'password' => 'test-password',
        ]);
        $this->actingAs($administrator, 'admin');

        return $administrator;
    }
}
