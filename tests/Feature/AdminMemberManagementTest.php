<?php

namespace Tests\Feature;

use App\Filament\Resources\MemberResource\Pages\ListMembers;
use App\Filament\Resources\MemberResource\Pages\AdjustMemberBalance;
use App\Models\Administrator;
use App\Models\User;
use App\Models\WalletEntry;
use App\Services\Wallet;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class AdminMemberManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_member_list_merges_the_account_and_shows_registration_origin(): void
    {
        $this->signInAdministrator();
        $member = User::factory()->create([
            'name' => 'Alternate member name', 'phone' => '+6581234567',
            'registration_ip' => '2001:db8::10', 'registration_country' => 'SG',
        ]);
        $legacy = User::factory()->create(['name' => 'Legacy member account', 'phone' => null]);

        Livewire::test(ListMembers::class)
            ->assertSee('会员账号')
            ->assertSee('注册 IP')
            ->assertSee('注册国家')
            ->assertSee($member->phone)
            ->assertSee($member->registration_ip)
            ->assertSee($member->registration_country)
            ->assertSee($legacy->name)
            ->assertDontSee($member->name)
            ->searchTable($member->phone)
            ->assertCanSeeTableRecords([$member])
            ->assertCanNotSeeTableRecords([$legacy]);
    }

    public function test_admin_edits_member_contact_details_and_revokes_sessions_when_login_phone_changes(): void
    {
        $this->signInAdministrator();
        $member = User::factory()->create(['phone' => '+6581234567', 'telegram' => 'before']);
        $token = $member->issueApiToken();

        Livewire::test(ListMembers::class)
            ->mountAction(TestAction::make('edit')->table($member))
            ->assertSchemaStateSet(['telegram' => 'before'])
            ->setActionData([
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
