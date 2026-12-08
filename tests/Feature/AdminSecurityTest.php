<?php

namespace Tests\Feature;

use App\Filament\Pages\AdminLogin;
use App\Filament\Resources\AdministratorResource;
use App\Filament\Resources\AdministratorResource\Pages\ManageAdministrators;
use App\Filament\Resources\HelpArticleResource;
use App\Filament\Resources\Payments\DepositResource;
use App\Filament\Resources\Payments\PaymentNetworkResource;
use App\Models\Administrator;
use App\Services\AdministratorAccounts;
use App\Support\AdminAccess;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class AdminSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_account_must_change_password_and_bind_totp_before_access(): void
    {
        $admin = Administrator::create([
            'name' => 'Finance', 'username' => 'finance1', 'password' => 'temporary-password',
            'role' => AdminAccess::FINANCE, 'must_change_password' => true,
            'requires_totp' => true, 'ip_allowlist' => ['127.0.0.0/24'],
        ]);

        Livewire::test(AdminLogin::class)->set('data.email', $admin->username)
            ->set('data.password', 'temporary-password')->call('authenticate')->assertHasNoErrors();

        $this->get('/admin')->assertRedirect(route('admin.security.setup'));
        $this->get(route('admin.security.setup'))->assertOk();
        $secret = session('admin.enrollment.secret');
        $generator = app(Google2FA::class);
        $this->post(route('admin.security.update'), [
            'current_password' => 'temporary-password',
            'password' => 'new-admin-password', 'password_confirmation' => 'new-admin-password',
            'code' => $generator->getCurrentOtp($secret),
        ])->assertRedirect('/admin');

        $admin->refresh();
        $this->assertTrue(Hash::check('new-admin-password', $admin->password));
        $this->assertSame($secret, $admin->getAppAuthenticationSecret());
        $this->assertFalse($admin->must_change_password);
        $this->assertFalse($admin->consumeTotp($generator->getCurrentOtp($secret)));
        $this->assertTrue($admin->allows('funds.payout'));
        $this->assertFalse($admin->allows('system.manage'));
    }

    public function test_accounts_store_only_the_generated_password_hash_and_revoke_old_sessions(): void
    {
        $owner = Administrator::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'stable-password']);
        $this->actingAs($owner, 'admin');

        Livewire::test(ManageAdministrators::class)->callAction(TestAction::make('createAccount')->table(), data: [
            'username' => 'Support.One', 'name' => 'Support', 'role' => AdminAccess::CUSTOMER_SERVICE,
            'ip_allowlist' => "127.0.0.0/24\n2001:db8::/32",
        ])->assertHasNoActionErrors();
        $account = Administrator::query()->where('username', 'support.one')->firstOrFail();
        $this->assertNull($account->email);
        $this->assertTrue($account->needsSecuritySetup());
        $this->assertSame(['127.0.0.0/24', '2001:db8::/32'], $account->ip_allowlist);
        $this->assertSame('bcrypt', Hash::info($account->password)['algoName']);
        $this->assertTrue($account->canSignInFrom('2001:db8::1'));
        $this->assertFalse($account->canSignInFrom('198.51.100.1'));

        app(AdministratorAccounts::class)->setEnabled($owner, $account, false);
        app(AdministratorAccounts::class)->setEnabled($owner, $account, true);
        $this->assertSame(2, $account->fresh()->session_version);
        $this->actingAs($account->fresh(), 'admin')->get('/admin')->assertRedirect('/admin/login');
        $this->assertGuest('admin');
    }

    public function test_roles_are_checked_on_backend_routes(): void
    {
        $finance = Administrator::create([
            'name' => 'Finance', 'username' => 'finance2', 'password' => 'finance-password', 'role' => AdminAccess::FINANCE,
        ]);
        $this->actingAs($finance, 'admin');
        $this->get(DepositResource::getUrl())->assertOk();
        $this->get(PaymentNetworkResource::getUrl())->assertForbidden();
        $this->get(HelpArticleResource::getUrl())->assertForbidden();
        $this->get(AdministratorResource::getUrl())->assertForbidden();
    }

    public function test_administrator_can_set_a_confirmed_password_and_revoke_old_sessions(): void
    {
        $owner = Administrator::create(['name' => 'Owner', 'username' => 'owner', 'password' => 'owner-password']);
        $account = Administrator::create([
            'name' => 'Finance', 'username' => 'finance', 'password' => 'temporary-password',
            'role' => AdminAccess::FINANCE, 'must_change_password' => true, 'requires_totp' => true,
        ]);
        $totp = app(Google2FA::class);
        $secret = $totp->generateSecretKey();
        $account->saveAppAuthenticationSecret($secret);
        $account->forceFill(['remember_token' => 'previous-remember-token'])->save();
        $this->actingAs($owner, 'admin');

        $action = TestAction::make('changePassword')->table($account);
        Livewire::test(ManageAdministrators::class)->assertSee('修改账号密码')
            ->callAction($action, data: ['password' => 'new-admin-password', 'password_confirmation' => 'different-password'])
            ->assertHasActionErrors(['password_confirmation' => 'same']);
        $this->assertTrue(Hash::check('temporary-password', $account->fresh()->password));

        Livewire::test(ManageAdministrators::class)
            ->callAction($action, data: ['password' => 'too-short', 'password_confirmation' => 'too-short'])
            ->assertHasActionErrors(['password']);
        Livewire::test(ManageAdministrators::class)
            ->callAction($action, data: ['password' => 'new-admin-password', 'password_confirmation' => 'new-admin-password'])
            ->assertHasNoActionErrors();

        $account->refresh();
        $this->assertTrue(Hash::check('new-admin-password', $account->password));
        $this->assertFalse(Hash::check('temporary-password', $account->password));
        $this->assertFalse($account->must_change_password);
        $this->assertSame($secret, $account->getAppAuthenticationSecret());
        $this->assertSame(1, $account->session_version);
        $this->assertNull($account->remember_token);

        $this->actingAs($account, 'admin')->get('/admin')->assertRedirect('/admin/login');
        Livewire::test(AdminLogin::class)->set('data.email', 'finance')->set('data.password', 'new-admin-password')
            ->call('authenticate')->assertHasNoErrors()
            ->set('data.multiFactor.app.code', $totp->getCurrentOtp($secret))->call('authenticate')->assertHasNoErrors();
        $this->assertAuthenticatedAs($account, 'admin');
    }

    public function test_enrolled_login_rejects_replayed_totp(): void
    {
        $account = Administrator::create(['name' => 'Owner', 'username' => 'owner', 'password' => 'correct-password']);
        $totp = app(Google2FA::class);
        $secret = $totp->generateSecretKey();
        $account->saveAppAuthenticationSecret($secret);
        $code = $totp->getCurrentOtp($secret);

        Livewire::test(AdminLogin::class)->set('data.email', 'owner')->set('data.password', 'correct-password')
            ->call('authenticate')->assertHasNoErrors()
            ->set('data.multiFactor.app.code', $code)->call('authenticate')->assertHasNoErrors()->assertRedirect('/admin');

        $this->assertAuthenticatedAs($account, 'admin');
        $this->assertFalse($account->consumeTotp($code));
    }
}
