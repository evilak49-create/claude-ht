<?php

namespace Tests\Feature;

use App\Filament\Resources\Payments\Pages\ReviewWithdrawal;

use App\Filament\Pages\SweepFunds;
use App\Filament\Pages\SweepDetails;
use App\Filament\Resources\Payments\Pages\ManageDepositAddresses;
use App\Filament\Resources\Payments\Pages\ManageDepositMethods;
use App\Filament\Resources\Payments\Pages\ManageDeposits;
use App\Filament\Resources\Payments\Pages\ManagePaymentNetworks;
use App\Filament\Resources\Payments\Pages\ManagePayoutAccounts;
use App\Filament\Resources\Payments\Pages\ManageWithdrawals;
use App\Filament\Resources\Payments\Pages\ManageWithdrawalSettings;
use App\Filament\Resources\Payments\WithdrawalResource;
use App\Jobs\CheckDepositChain;
use App\Models\Administrator;
use App\Models\Deposit;
use App\Models\DepositAddress;
use App\Models\DepositMethod;
use App\Models\PaymentNetwork;
use App\Models\PayoutAccount;
use App\Models\User;
use App\Models\Withdrawal;
use App\Models\WithdrawalSetting;
use App\Services\ManualSweep;
use App\Services\Payments;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class PaymentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_member_payment_requests_are_not_capped_by_request_count(): void
    {
        $this->withToken(User::factory()->create()->issueApiToken());
        for ($i = 0; $i < 125; $i++) {
            $this->getJson('/api/v1/withdrawals/settings')->assertOk();
        }

        for ($i = 0; $i < 16; $i++) {
            $this->postJson('/api/v1/withdrawals')->assertUnprocessable();
        }

        for ($i = 0; $i < 11; $i++) {
            $this->putJson('/api/v1/payout-address')->assertUnprocessable();
        }
        $this->getJson('/api/v1/promotion/events')->assertOk();
        $this->putJson('/api/v1/me/password')->assertUnprocessable();
        $this->getJson('/api/v1/withdrawals/settings')->assertOk();
    }

    public function test_payment_lists_format_creation_time_in_utc_plus_eight_and_sort_newest_first(): void
    {
        $admin = Administrator::query()->create([
            'name' => 'Finance', 'email' => 'sort-finance@example.test', 'password' => 'test-password', 'role' => 'finance',
        ]);
        $this->actingAs($admin, 'admin');
        $member = User::factory()->create();
        $address = DepositAddress::query()->create(['user_id' => $member->id, 'network' => 'BEP20', 'address' => '0x'.str_repeat('1', 40)]);
        $method = DepositMethod::query()->create(['token' => 'USDT', 'network' => 'BEP20', 'contract' => '0x'.str_repeat('2', 40), 'confirmations' => 2]);

        $deposits = [];
        $withdrawals = [];
        foreach (['2026-12-05 16:00:07', '2026-12-05 15:59:59', '2026-12-05 16:00:07'] as $index => $date) {
            $deposits[] = Deposit::query()->create([
                'user_id' => $member->id, 'deposit_address_id' => $address->id, 'deposit_method_id' => $method->id,
                'network' => 'BEP20', 'transaction_hash' => str_repeat(dechex($index + 1), 64), 'transfer_index' => 0,
                'amount' => '10', 'amount_cents' => 1000, 'status' => 'confirming', 'confirmations' => 1,
                'required_confirmations' => 2, 'created_at' => $date,
            ]);
            $withdrawals[] = Withdrawal::query()->create([
                'user_id' => $member->id, 'address' => $address->address, 'amount_cents' => 1000, 'fee_cents' => 0,
                'total_debit_cents' => 1000, 'status' => 'review', 'idempotency_key' => 'order-sort-'.$index, 'created_at' => $date,
            ]);
        }

        Livewire::test(ManageDeposits::class)
            ->assertCanSeeTableRecords([$deposits[2], $deposits[0], $deposits[1]], inOrder: true)
            ->assertSee('创建时间（UTC+8）')
            ->assertSee('2026-12-06 00:00:07')
            ->assertSee('2026-12-05 23:59:59')
            ->assertTableColumnExists('status', fn ($column) => $column->getColor('credited') === 'success' && $column->getColor('confirming') === 'info')
            ->assertTableColumnExists('sweep_status', fn ($column) => $column->getColor('failed') === 'danger' && $column->getColor('waiting_fee') === 'warning');
        Livewire::test(ManageWithdrawals::class)
            ->assertCanSeeTableRecords([$withdrawals[2], $withdrawals[0], $withdrawals[1]], inOrder: true)
            ->assertSee('创建时间（UTC+8）')
            ->assertSee('2026-12-06 00:00:07')
            ->assertSee('2026-12-05 23:59:59')
            ->assertTableColumnExists('status', fn ($column) => $column->getColor('completed') === 'success'
                && $column->getColor('failed') === 'danger'
                && $column->getColor('review') === 'warning'
                && $column->getColor('transfer') === 'info'
                && $column->getColor('cancelled') === 'gray');
    }

    public function test_withdrawal_management_shows_every_status_by_default(): void
    {
        $admin = Administrator::query()->create(['name' => 'Payout Operator', 'email' => 'payout-list@example.test', 'password' => 'local-password', 'role' => 'finance']);
        $this->actingAs($admin, 'admin');
        $member = User::factory()->create();
        $orders = collect(['review', 'transfer', 'completed'])->map(fn (string $status) => Withdrawal::query()->create([
            'user_id' => $member->id, 'idempotency_key' => 'payout-list-'.$status,
            'address' => '0x'.str_repeat('4', 40), 'amount_cents' => 1000, 'fee_cents' => 0,
            'total_debit_cents' => 1000, 'token' => 'USDT', 'network' => 'BEP20', 'status' => $status,
        ]));

        Livewire::test(ManageWithdrawals::class)
            ->assertCanSeeTableRecords($orders)
            ->filterTable('status', 'review')
            ->assertCanSeeTableRecords($orders->take(1))
            ->assertCanNotSeeTableRecords($orders->skip(1));
    }

    public function test_withdrawal_rules_default_to_enabled_with_no_fee(): void
    {
        $initial = WithdrawalSetting::query()->findOrFail(1);
        $this->assertTrue($initial->enabled);
        $this->assertSame(0, $initial->fee_cents);

        $rule = WithdrawalSetting::query()->create(['token' => 'USDC', 'network' => 'TRC20', 'minimum_cents' => 1000])->refresh();
        $this->assertTrue($rule->enabled);
        $this->assertSame(0, $rule->fee_cents);
        $this->assertSame(0, $rule->fee_bps);
    }

    public function test_split_payout_requires_signer_acceptance_and_sends_only_the_approval_fragment(): void
    {
        $this->configureGateway();
        config(['payments.gateway_url' => null, 'payments.custody_url' => 'https://custody.example', 'payments.custody_token' => 'test-custody']);
        $source = '0x'.str_repeat('2', 40);
        $member = User::factory()->create(['balance_cents' => 15000, 'payout_address' => '0x'.str_repeat('1', 40)]);
        $member->forceFill(['payment_password' => '123456'])->save();
        $account = \App\Models\PayoutAccount::query()->create([
            'network' => 'BEP20', 'token' => 'USDT', 'address' => $source, 'enabled' => true, 'uses_split_key' => true,
            'signing_account' => 'payout-key:BEP20:'.$source,
        ]);
        $headers = ['Authorization' => 'Bearer '.$member->issueApiToken(), 'Idempotency-Key' => 'split-approved-withdrawal'];
        $order = $this->postJson('/api/v1/withdrawals', [
            'amount_cents' => 4000, 'confirmed_address' => $member->payout_address, 'confirmed_fee_cents' => 0,
            'token' => 'USDT', 'network' => 'BEP20', 'payment_password' => '123456',
        ], $headers)->assertCreated()->json('data.id');
        Http::fake(['https://custody.example/payouts/authorize' => Http::sequence()
            ->push(['error' => 'payout_key_mismatch'], 422)->push(['status' => 'queued'], 202)]);
        $suffix = str_repeat('a', 55);

        $admin = Administrator::query()->create([
            'name' => 'Payout Operator', 'email' => 'payout@example.test', 'password' => 'local-password', 'role' => 'finance',
        ]);
        $this->actingAs($admin, 'admin');
        $withdrawal = Withdrawal::query()->findOrFail($order);
        $action = TestAction::make('approve')->table($withdrawal);
        $approval = ['payout_account_id' => $account->id, 'key_suffix' => $suffix];
        $details = WithdrawalResource::getUrl('view', ['record' => $withdrawal]);

        Livewire::test(ManageWithdrawals::class)
            ->callAction($action, data: $approval)
            ->assertHasActionErrors(['key_suffix'])
            ->assertNotNotified('通过成功')
            ->assertNoRedirect();
        $this->assertDatabaseHas('withdrawals', ['id' => $order, 'status' => 'review', 'payout_account_id' => null]);

        Livewire::test(ManageWithdrawals::class)
            ->callAction($action, data: $approval)
            ->assertHasNoActionErrors()
            ->assertNotified('通过成功')
            ->assertRedirect($details);
        $this->get($details)->assertOk()->assertSee($withdrawal->order_no)->assertSee('出款中')
            ->assertDontSee($withdrawal->idempotency_key);
        $this->artisan('payments:dispatch')->assertSuccessful();
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request['key_suffix'] === $suffix
            && $request['reference'] === "withdrawal:{$order}" && $request['source_address'] === $source
            && ! isset($request['key_prefix']) && ! isset($request['private_key']));
        $this->assertDatabaseHas('withdrawals', [
            'id' => $order, 'status' => 'transfer', 'payout_account_id' => $account->id, 'reviewed_by' => $admin->id,
        ]);
        $this->assertSame(11000, $member->fresh()->balance_cents);
    }

    public function test_deleting_payout_configuration_preserves_accounts_linked_to_withdrawals_and_order_fees(): void
    {
        $this->configureGateway();
        $admin = Administrator::query()->create(['name' => 'Payout Config Operator', 'email' => 'payout-config@example.test', 'password' => 'local-password']);
        $this->actingAs($admin, 'admin');
        $this->createPayoutAccount('BEP20', '0x'.str_repeat('2', 40));
        $this->createPayoutAccount('BEP20', '0x'.str_repeat('3', 40));
        [$unused, $used] = PayoutAccount::query()->orderBy('id')->get()->all();
        $member = User::factory()->create();
        $order = Withdrawal::query()->create([
            'user_id' => $member->id, 'payout_account_id' => $used->id, 'idempotency_key' => 'payout-config-history',
            'address' => '0x'.str_repeat('4', 40), 'amount_cents' => 950, 'fee_cents' => 50,
            'total_debit_cents' => 1000, 'token' => 'USDT', 'network' => 'BEP20', 'status' => 'completed',
        ]);

        Livewire::test(ManagePayoutAccounts::class)
            ->assertActionHidden(TestAction::make('delete')->table($used))
            ->callAction(TestAction::make('edit')->table($used), data: ['enabled' => false])
            ->assertHasNoActionErrors();
        $this->assertFalse($used->fresh()->enabled);
        $this->assertSame($used->id, $order->fresh()->payout_account_id);

        Livewire::test(ManagePayoutAccounts::class)->callAction(TestAction::make('delete')->table($unused))
            ->assertNotified('付款账户已删除');
        $this->assertModelMissing($unused);

        $setting = WithdrawalSetting::query()->where(['network' => 'BEP20', 'token' => 'USDT'])->sole();
        $this->assertTrue(app(Payments::class)->quote($member)['enabled']);
        Livewire::test(ManageWithdrawalSettings::class)->callAction(TestAction::make('delete')->table($setting))
            ->assertNotified('手续费规则已删除');
        $this->assertModelMissing($setting);
        $this->assertFalse(app(Payments::class)->quote($member)['enabled']);
        $this->assertSame(50, $order->fresh()->fee_cents);
    }

    public function test_editing_a_payout_account_can_replace_its_registered_key_fragment(): void
    {
        $this->configureGateway();
        config(['payments.custody_url' => 'https://custody.example', 'payments.custody_token' => 'test-custody']);
        $admin = Administrator::query()->create(['name' => 'Payout Config Operator', 'email' => 'payout-key@example.test', 'password' => 'local-password']);
        $this->actingAs($admin, 'admin');
        $address = '0x'.str_repeat('2', 40);
        $reference = 'payout-key:BEP20:'.$address;
        $account = PayoutAccount::query()->create([
            'network' => 'BEP20', 'token' => 'USDT', 'address' => $address, 'enabled' => true,
            'uses_split_key' => true, 'signing_account' => $reference,
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://custody.example/payout-keys/replace' => Http::response(['key_reference' => $reference])]);
        $action = TestAction::make('edit')->table($account);

        Livewire::test(ManagePayoutAccounts::class)->callAction($action, data: ['key_prefix' => ''])
            ->assertHasNoActionErrors();
        Http::assertNothingSent();

        $newFragment = str_repeat('a', 23);
        Livewire::test(ManagePayoutAccounts::class)->callAction($action, data: ['key_prefix' => $newFragment])
            ->assertHasNoActionErrors();
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://custody.example/payout-keys/replace'
            && $request->hasHeader('Idempotency-Key', $reference)
            && $request->data() === [
                'reference' => $reference, 'network' => 'BEP20', 'address' => $address, 'key_prefix' => $newFragment,
            ]);
        $this->assertSame($reference, $account->fresh()->signing_account);
        $this->assertTrue($account->fresh()->uses_split_key);
    }

    public function test_deposit_address_list_distinguishes_remaining_and_received_amounts_by_token(): void
    {
        $admin = Administrator::query()->create([
            'name' => 'Finance', 'email' => 'address-finance@example.test', 'password' => 'test-password', 'role' => 'finance',
        ]);
        $this->actingAs($admin, 'admin');

        $member = User::factory()->create();
        $address = DepositAddress::query()->create(['user_id' => $member->id, 'network' => 'BEP20', 'address' => '0x'.str_repeat('1', 40)]);
        $empty = DepositAddress::query()->create(['user_id' => User::factory()->create()->id, 'network' => 'BEP20', 'address' => '0x'.str_repeat('2', 40)]);
        $usdt = DepositMethod::query()->create(['token' => 'USDT', 'network' => 'BEP20', 'contract' => '0x'.str_repeat('3', 40), 'confirmations' => 2]);
        $usdc = DepositMethod::query()->create(['token' => 'USDC', 'network' => 'BEP20', 'contract' => '0x'.str_repeat('4', 40), 'confirmations' => 2]);
        foreach ([
            [$usdt, '10.123456789012345678', 'credited', 'completed'],
            [$usdt, '2.5', 'credited', 'waiting_fee'],
            [$usdt, '0.000000000000000001', 'below_precision', null],
            [$usdt, '60', 'confirming', null],
            [$usdc, '5.25', 'credited', 'completed'],
        ] as $index => [$method, $amount, $status, $sweepStatus]) {
            Deposit::query()->create([
                'user_id' => $member->id, 'deposit_address_id' => $address->id, 'deposit_method_id' => $method->id,
                'network' => 'BEP20', 'transaction_hash' => str_repeat(dechex($index + 1), 64), 'transfer_index' => 0,
                'amount' => $amount, 'amount_cents' => 0, 'status' => $status, 'sweep_status' => $sweepStatus,
                'confirmations' => $status === 'confirming' ? 1 : 2, 'required_confirmations' => 2,
            ]);
        }

        Livewire::test(ManageDepositAddresses::class)
            ->assertSee('地址余额')
            ->assertSee('累计收款')
            ->assertSee('2.500000000000000001 USDT')
            ->assertSee('12.623456789012345679 USDT')
            ->assertDontSee('60 USDT')
            ->assertTableColumnStateSet('address_balance', ['0 USDC', '2.500000000000000001 USDT'], $address)
            ->assertTableColumnStateSet('total_received', ['5.25 USDC', '12.623456789012345679 USDT'], $address)
            ->assertTableColumnStateSet('address_balance', null, $empty)
            ->assertTableColumnStateSet('total_received', null, $empty);
    }

    public function test_repeated_deposit_address_and_check_requests_reuse_existing_work(): void
    {
        $this->configureGateway();
        Queue::fake();
        config(['payments.custody_url' => 'https://custody.example', 'payments.custody_token' => 'isolated-test-credential']);
        $member = User::factory()->create();
        $address = '0x'.str_repeat('1', 40);
        $headers = ['Authorization' => 'Bearer '.$member->issueApiToken()];
        $input = ['token' => 'USDT', 'network' => 'BEP20'];

        PaymentNetwork::query()->whereKey('BEP20')->update(['enabled' => true]);
        DepositMethod::query()->create($input + ['contract' => '0x'.str_repeat('2', 40), 'confirmations' => 2, 'enabled' => true]);
        DepositAddress::query()->create(['user_id' => $member->id, 'network' => 'BEP20', 'address' => $address]);

        for ($i = 0; $i < 32; $i++) {
            $this->getJson('/api/v1/deposits/status', $headers)->assertOk();
        }
        for ($i = 0; $i < 31; $i++) {
            $this->postJson('/api/v1/deposits/address', $input, $headers)->assertOk()->assertJsonPath('data.address', $address);
        }
        for ($i = 0; $i < 11; $i++) {
            $this->postJson('/api/v1/deposits/checks', $input, $headers)->assertAccepted();
        }
        $this->getJson('/api/v1/deposits/methods', $headers)->assertOk();
        Queue::assertPushed(CheckDepositChain::class, 1);
    }

    public function test_deposit_check_queues_once_expires_and_can_still_report_a_late_credit(): void
    {
        $this->configureGateway();
        config(['payments.custody_url' => 'https://custody.example', 'payments.custody_token' => 'isolated-test-credential']);
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake(['https://custody.example/deposit-checks' => Http::response(['status' => 'watching'], 202)]);
        $member = User::factory()->create();
        $other = User::factory()->create();
        $address = '0x'.str_repeat('1', 40);
        $contract = '0x'.str_repeat('2', 40);
        PaymentNetwork::query()->whereKey('BEP20')->update(['enabled' => true]);
        DepositMethod::query()->create(['token' => 'USDT', 'network' => 'BEP20', 'contract' => $contract, 'confirmations' => 2, 'enabled' => true]);
        DepositAddress::query()->create(['user_id' => $member->id, 'network' => 'BEP20', 'address' => $address]);
        $headers = ['Authorization' => 'Bearer '.$member->issueApiToken()];
        $otherHeaders = ['Authorization' => 'Bearer '.$other->issueApiToken()];
        $input = ['token' => 'USDT', 'network' => 'BEP20'];
        $path = '/api/v1/deposits/checks';
        $query = $path.'?'.http_build_query($input);

        $this->postJson($path, $input, $otherHeaders)->assertNotFound();
        $this->getJson($query, $headers)->assertOk()->assertJsonPath('data', null);
        $this->postJson($path, $input, $headers)->assertAccepted()->assertJsonPath('data.status', 'checking');
        $this->postJson($path, $input, $headers)->assertAccepted()->assertJsonPath('data.status', 'checking');
        Queue::assertPushed(CheckDepositChain::class, 1);
        app()->call([Queue::pushed(CheckDepositChain::class)->sole(), 'handle']);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://custody.example/deposit-checks'
            && $request['address'] === $address && $request['contract'] === $contract
            && $request['reference'] === $request->header('Idempotency-Key')[0]);
        $this->getJson($query, $otherHeaders)->assertOk()->assertJsonPath('data', null);
        $this->travel(3)->minutes();
        $this->getJson($query, $headers)->assertOk()->assertJsonPath('data.status', 'timed_out');

        $event = ['type' => 'deposit', 'contract' => $contract, 'address' => $address,
            'transaction_hash' => str_repeat('e', 64), 'transfer_index' => 1, 'amount' => '25.20', 'confirmations' => 1] + $input;
        $this->sendCallback($event)->assertNoContent();
        $this->getJson($query, $headers)->assertOk()->assertJsonPath('data.status', 'chain_pending');
        $operator = Administrator::query()->create(['name' => 'Finance', 'email' => 'finance@example.test', 'password' => 'test-password']);
        $this->actingAs($operator, 'admin');
        Livewire::test(\App\Filament\Resources\Payments\Pages\ManageDeposits::class)
            ->callAction(TestAction::make('verify')->table(Deposit::query()->sole()))
            ->assertNotified('已提交链上核对');
        Http::assertSent(fn (Request $request) => $request->url() === 'https://custody.example/deposit-checks'
            && ($request->data()['transaction_hash'] ?? null) === $event['transaction_hash'] && $request['address'] === $address);
        $this->postJson($path, $input, $headers)->assertAccepted()->assertJsonPath('data.status', 'chain_pending');
        Queue::assertPushed(CheckDepositChain::class, 1);
        $event['confirmations'] = 2;
        $this->sendCallback($event)->assertNoContent();
        $this->getJson($query, $headers)->assertOk()->assertJsonPath('data.status', 'credited')->assertJsonPath('data.amount_cents', 2520);
        $this->postJson($path, $input, $headers)->assertAccepted()->assertJsonPath('data.status', 'checking');
        Queue::assertPushed(CheckDepositChain::class, 2);
    }

    public function test_withdrawal_checks_confirmed_details_and_rejects_without_double_debit(): void
    {
        $this->configureGateway();
        $firstAddress = '0x'.str_repeat('1', 40);
        $secondAddress = '0x'.str_repeat('2', 40);
        $user = User::factory()->create(['balance_cents' => 15000, 'payout_address' => $firstAddress]);
        WithdrawalSetting::query()->findOrFail(1)->update(['enabled' => true, 'minimum_cents' => 1000, 'fee_cents' => 200]);
        $payments = app(Payments::class);
        $quote = $payments->quote($user, 4000);
        $user->forceFill(['payout_address' => $secondAddress])->save();

        $changed = $payments->requestWithdrawal($user->id, 4000, $quote['address'], $quote['fee_cents'], 'attempt-1');

        $this->assertSame($secondAddress, $changed['quote']['address']);
        $this->assertDatabaseCount('withdrawals', 0);
        $this->assertSame(15000, $user->fresh()->balance_cents);
        $withdrawal = $payments->requestWithdrawal($user->id, 4000, $secondAddress, 200, 'attempt-1')['withdrawal'];
        $retried = $payments->requestWithdrawal($user->id, 4000, $secondAddress, 200, 'attempt-1')['withdrawal'];
        $this->assertSame($withdrawal->id, $retried->id);
        $this->assertSame(11000, $user->fresh()->balance_cents);
        $this->assertSame(3800, $withdrawal->amount_cents);

        $administrator = Administrator::query()->create([
            'name' => 'Finance reviewer', 'email' => 'finance-reviewer@example.test', 'password' => 'test-password',
        ]);
        $this->actingAs($administrator, 'admin');
        Livewire::test(ReviewWithdrawal::class, ['record' => $withdrawal->id, 'decision' => 'reject'])
            ->fillForm(['reason' => '<p><strong>Test rejection</strong></p>'])->call('save')->assertHasNoErrors();
        $payments->reject($withdrawal->id, 'Test rejection');

        $this->assertSame(11000, $user->fresh()->balance_cents);
        $this->assertSame('rejected', $withdrawal->fresh()->publicStatus());
        $this->assertSame('Test rejection', $withdrawal->fresh()->failure_reason);
        $this->assertDatabaseCount('wallet_entries', 1);
        $cancelled = $payments->requestWithdrawal($user->id, 4000, $secondAddress, 200, 'attempt-2')['withdrawal'];
        Livewire::test(ReviewWithdrawal::class, ['record' => $cancelled->id, 'decision' => 'cancel'])
            ->fillForm(['reason' => '<p>Cancellation</p>'])->call('save')->assertHasNoErrors();
        $payments->cancel($cancelled->id, 'Cancellation');
        $this->assertSame(11000, $user->fresh()->balance_cents);
        $this->assertSame('cancelled', $cancelled->fresh()->publicStatus());
    }

    public function test_withdrawal_records_are_scoped_and_summarize_the_entire_date_range(): void
    {
        $member = User::factory()->create();
        $other = User::factory()->create();
        $base = ['address' => '0x'.str_repeat('1', 40), 'fee_cents' => 200];
        $create = fn (User $owner, string $status, int $amount, string $created, string $key) => Withdrawal::query()->create([
            'user_id' => $owner->id, 'status' => $status, 'amount_cents' => $amount, 'total_debit_cents' => $amount + 200,
            'idempotency_key' => $key, 'created_at' => $created,
        ] + $base);
        $create($member, 'completed', 7000, '2026-12-03 15:59:59', 'previous-day');
        $create($member, 'review', 2500, '2026-12-03 16:00:00', 'review');
        $create($member, 'transfer', 1000, '2026-12-04 03:00:00', 'transfer');
        $withdrawal = $create($member, 'completed', 5000, '2026-12-04 03:01:00', 'completed');
        $this->assertMatchesRegularExpression('/^TX-[0-9]{6}-[23456789ABCDEFGHJKMNPQRSTUVWXYZ]{6}$/D', $withdrawal->order_no);
        $create($member, 'failed', 2000, '2026-12-04 03:02:00', 'failed');
        $create($other, 'completed', 9000, '2026-12-04 03:03:00', 'other');

        $path = '/api/v1/withdrawals/records';
        $this->getJson($path)->assertUnauthorized();
        $range = $path.'?date_from=2026-12-04&date_to=2026-12-04';
        $this->withToken($member->issueApiToken())->getJson($range.'&status=processing')
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.status', 'processing')
            ->assertJsonPath('data.0.amount_cents', 1000)->assertJsonPath('data.0.total_debit_cents', 1200)
            ->assertJsonPath('meta.completed_cents', 5000)->assertJsonPath('meta.processing_cents', 3500);
        $this->getJson($range.'&status=failed')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'failed')->assertJsonPath('meta.completed_cents', 5000);
        $this->getJson($path.'?order_no='.$withdrawal->order_no)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_no', $withdrawal->order_no);
        $this->getJson($path.'?status=completed')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.completed_cents', 12000);
        $this->getJson($path.'?date_from=2026-12-05&date_to=2026-12-04')
            ->assertUnprocessable()->assertJsonValidationErrors('date_to');
    }

    public function test_withdrawal_does_not_debit_when_gateway_configuration_is_missing(): void
    {
        config(['payments.gateway_url' => null]);
        $user = User::factory()->create(['balance_cents' => 15000, 'payout_address' => '0x'.str_repeat('1', 40)]);
        WithdrawalSetting::query()->findOrFail(1)->update(['enabled' => true]);
        $headers = ['Authorization' => 'Bearer '.$user->issueApiToken(), 'Idempotency-Key' => 'unconfigured-withdrawal'];

        $this->postJson('/api/v1/withdrawals/quote', ['amount_cents' => 4000], $headers)
            ->assertOk()->assertJsonPath('data.enabled', false)->assertJsonPath('data.can_submit', false);
        $this->postJson('/api/v1/withdrawals', ['amount_cents' => 4000, 'confirmed_address' => $user->payout_address, 'confirmed_fee_cents' => 0, 'token' => 'USDT', 'network' => 'BEP20', 'payment_password' => '123456'], $headers)
            ->assertUnprocessable();
        $this->assertSame(15000, $user->fresh()->balance_cents);
        $this->assertDatabaseCount('withdrawals', 0);
    }

    public function test_signed_transfer_updates_confirmations_and_credits_once(): void
    {
        $user = User::factory()->create();
        $address = '0x'.str_repeat('1', 40);
        $contract = '0x'.str_repeat('2', 40);
        PaymentNetwork::query()->where('code', 'BEP20')->update(['enabled' => true]);
        DepositMethod::query()->create(['token' => 'USDT', 'network' => 'BEP20', 'contract' => $contract, 'confirmations' => 12, 'enabled' => true]);
        DepositAddress::query()->create(['user_id' => $user->id, 'network' => 'BEP20', 'address' => $address]);
        config(['payments.webhook_secret' => str_repeat('a', 32)]);
        $event = ['type' => 'deposit', 'network' => 'BEP20', 'token' => 'USDT', 'contract' => $contract, 'address' => $address, 'transaction_hash' => str_repeat('b', 64), 'transfer_index' => 1, 'amount' => '50.25', 'confirmations' => 6];

        $this->postJson('/api/v1/payments/callback', $event)->assertUnauthorized();
        $this->sendCallback($event)->assertNoContent();
        $this->assertSame('confirming', Deposit::query()->sole()->status);
        $this->assertDatabaseCount('wallet_entries', 0);
        $event['confirmations'] = 12;
        $this->sendCallback($event)->assertNoContent();
        $this->sendCallback($event)->assertNoContent();
        $this->assertSame(5025, $user->fresh()->balance_cents);
        $this->assertDatabaseCount('wallet_entries', 1);
    }

    public function test_member_address_and_deposit_feed_are_scoped_and_credits_use_a_cursor(): void
    {
        $this->travelTo(now()->parse('2026-12-03T15:59:59Z'));
        $this->configureGateway();
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $address = '0x'.str_repeat('1', 40);
        $otherAddress = '0x'.str_repeat('2', 40);
        $usdt = '0x'.str_repeat('3', 40);
        $usdc = '0x'.str_repeat('4', 40);
        PaymentNetwork::query()->where('code', 'BEP20')->update(['enabled' => true, 'sweep_address' => $otherAddress]);
        DepositMethod::query()->create(['token' => 'USDT', 'network' => 'BEP20', 'contract' => $usdt, 'confirmations' => 2, 'enabled' => true]);
        DepositMethod::query()->create(['token' => 'USDC', 'network' => 'BEP20', 'contract' => $usdc, 'confirmations' => 2, 'enabled' => true]);
        Http::fake(['https://gateway.example/addresses' => fn (Request $request) => Http::response([
            'address' => $request['member_reference'] === (string) $user->id ? $address : $otherAddress,
        ])]);
        $headers = ['Authorization' => 'Bearer '.$user->issueApiToken()];
        $otherHeaders = ['Authorization' => 'Bearer '.$otherUser->issueApiToken()];

        $this->postJson('/api/v1/deposits/address', ['token' => 'USDT', 'network' => 'BEP20'], $headers)
            ->assertOk()->assertJsonPath('data.address', $address);
        $this->getJson('/api/v1/deposits/methods', $headers)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.token', 'USDT');
        $this->postJson('/api/v1/deposits/address', ['token' => 'USDC', 'network' => 'BEP20'], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->postJson('/api/v1/deposits/address', ['token' => 'USDT', 'network' => 'BEP20'], $otherHeaders)
            ->assertOk()->assertJsonPath('data.address', $otherAddress);
        Http::assertSentCount(2);

        $event = ['type' => 'deposit', 'network' => 'BEP20', 'token' => 'USDC', 'contract' => $usdc, 'address' => $address, 'transaction_hash' => str_repeat('a', 64), 'transfer_index' => 0, 'amount' => '25', 'confirmations' => 1];
        $this->sendCallback($event)->assertNoContent();
        $this->getJson('/api/v1/deposits/status?after=0&token=USDT&network=BEP20', $headers)->assertOk()->assertJsonCount(0, 'data.confirming');
        $this->getJson('/api/v1/deposits/status?after=0&token=USDC&network=BEP20', $headers)->assertOk()->assertJsonCount(1, 'data.confirming');
        $this->getJson('/api/v1/deposits/records', $headers)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', 'confirming')->assertJsonPath('data.0.amount_cents', null)
            ->assertJsonPath('data.0.transfer_amount', '25')->assertJsonPath('meta.confirming_cents', 2500);
        $event['confirmations'] = 2;
        $this->sendCallback($event)->assertNoContent();
        $result = $this->getJson('/api/v1/deposits/status?after=0', $headers)->assertOk()->assertJsonPath('data.credited.0.amount_cents', 2500);
        $this->getJson('/api/v1/deposits/status?after='.$result->json('data.cursor'), $headers)->assertOk()->assertJsonCount(0, 'data.credited');
        $this->getJson('/api/v1/deposits/status?after=0', $otherHeaders)->assertOk()->assertJsonCount(0, 'data.credited');
        $this->getJson('/api/v1/deposits/records', $headers)->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.status', 'credited')->assertJsonPath('data.0.amount_cents', 2500)
            ->assertJsonPath('data.0.token', 'USDC')->assertJsonPath('data.0.network', 'BEP20');
        $orderNo = Deposit::query()->where('user_id', $user->id)->value('order_no');
        $this->assertMatchesRegularExpression('/^CZ-[0-9]{6}-[23456789ABCDEFGHJKMNPQRSTUVWXYZ]{6}$/D', $orderNo);
        $this->getJson('/api/v1/deposits/records?order_no='.$orderNo, $headers)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_no', $orderNo);
        $this->getJson('/api/v1/deposits/records', $otherHeaders)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/deposits/records')->assertUnauthorized();

        $this->travelTo(now()->parse('2026-12-03T16:00:00Z'));
        $this->sendCallback(array_replace($event, [
            'transaction_hash' => str_repeat('e', 64), 'amount' => '30', 'confirmations' => 1,
        ]))->assertNoContent();
        $this->sendCallback(array_replace($event, [
            'transaction_hash' => str_repeat('f', 64), 'amount' => '0.004',
        ]))->assertNoContent();
        $records = '/api/v1/deposits/records?status=below_precision';
        $this->getJson($records, $headers)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.credited_cents', 2500)->assertJsonPath('meta.confirming_cents', 3000)
            ->assertJsonPath('data.0.transfer_amount', '0.004')->assertJsonPath('data.0.amount_cents', null);
        $this->getJson($records.'&date_from=2026-12-04&date_to=2026-12-04', $headers)->assertOk()
            ->assertJsonPath('meta.credited_cents', 0)->assertJsonPath('meta.confirming_cents', 3000)
            ->assertJsonPath('meta.total', 1);
        $this->getJson($records.'&date_from=2026-12-05&date_to=2026-12-04', $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('date_to');
    }

    public function test_manual_sweep_formats_the_exact_total_using_the_locked_decimal_library(): void
    {
        $sweep = app(ManualSweep::class);
        $deposits = collect([
            new \App\Models\Deposit(['amount' => '0.00000100']),
            new \App\Models\Deposit(['amount' => '2.00000100']),
        ]);

        $this->assertSame('2.000002', $sweep->total($deposits));
        $this->assertSame('0', $sweep->total(collect()));
    }

    public function test_gateway_dispatches_only_approved_payouts_and_completes_a_sweep_without_another_credit(): void
    {
        $this->configureGateway();
        Http::fake([
            'https://gateway.example/payouts' => Http::response([], 202),
            'https://gateway.example/sweeps' => Http::response([], 202),
        ]);
        $user = User::factory()->create(['balance_cents' => 15000, 'payout_address' => '0x'.str_repeat('1', 40)]);
        $network = 'BEP20';
        $destination = '0x'.str_repeat('2', 40);
        $contract = '0x'.str_repeat('3', 40);
        $depositAddress = '0x'.str_repeat('4', 40);
        PaymentNetwork::query()->whereKey($network)->update(['enabled' => true, 'sweep_address' => $destination]);
        DepositMethod::query()->create(['token' => 'USDT', 'network' => $network, 'contract' => $contract, 'confirmations' => 12, 'enabled' => true]);
        DepositAddress::query()->create(['user_id' => $user->id, 'network' => $network, 'address' => $depositAddress]);
        WithdrawalSetting::query()->findOrFail(1)->update(['enabled' => true, 'fee_cents' => 200]);
        $user->forceFill(['payment_password' => '123456'])->save();
        $this->createPayoutAccount($network, $destination);
        $headers = ['Authorization' => 'Bearer '.$user->issueApiToken(), 'Idempotency-Key' => 'approved-withdrawal'];
        $order = $this->postJson('/api/v1/withdrawals', ['amount_cents' => 4000, 'confirmed_address' => $user->payout_address, 'confirmed_fee_cents' => 200, 'token' => 'USDT', 'network' => 'BEP20', 'payment_password' => '123456'], $headers)
            ->assertCreated()->assertJsonPath('data.status', 'processing')->json('data');
        $this->artisan('payments:dispatch')->assertSuccessful();
        Http::assertNothingSent();
        app(Payments::class)->approve($order['id']);
        $this->sendCallback(['type' => 'deposit', 'network' => $network, 'token' => 'USDT', 'contract' => $contract, 'address' => $depositAddress,
            'transaction_hash' => str_repeat('c', 64), 'transfer_index' => 0, 'amount' => '25', 'confirmations' => 12])->assertNoContent();

        $this->artisan('payments:dispatch')->assertSuccessful();
        Http::assertSentCount(1);
        $administrator = Administrator::query()->create(['name' => 'Sweep operator', 'email' => 'sweep@example.test', 'password' => 'test-password']);
        $batch = \Illuminate\Support\Facades\DB::table('sweep_batches')->insertGetId(['token' => 'USDT', 'network' => $network, 'destination' => $destination, 'administrator_id' => $administrator->id]);
        Deposit::query()->update(['sweep_batch_id' => $batch, 'sweep_destination' => $destination]);
        $this->artisan('payments:dispatch')->assertSuccessful();
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://gateway.example/payouts'
            && $request->hasHeader('Idempotency-Key', 'withdrawal:'.$order['id']) && $request['amount_cents'] === 3800);
        $sweepReference = 'sweep:'.Deposit::query()->sole()->id.':1';
        Http::assertSent(fn (Request $request) => $request->url() === 'https://gateway.example/sweeps'
            && $request->hasHeader('Idempotency-Key', $sweepReference) && $request['address'] === $destination);
        $this->getJson('/api/v1/withdrawals/'.$order['id'], $headers)->assertOk()->assertJsonPath('data.status', 'processing');
        $this->sendCallback(['type' => 'payout', 'reference' => 'withdrawal:'.$order['id'], 'status' => 'completed', 'address' => $user->payout_address,
            'amount_cents' => 3800, 'transaction_hash' => str_repeat('d', 64)])->assertNoContent();
        config(['payments.custody_url' => 'https://custody.example', 'payments.custody_token' => 'isolated-test-credential']);
        Http::preventStrayRequests();
        $this->travel(6)->minutes();
        $this->artisan('payments:dispatch')->assertSuccessful();
        $this->assertSame('gateway', Deposit::query()->sole()->sweep_signer);
        $this->assertCount(2, Http::recorded(fn (Request $request) => $request->url() === 'https://gateway.example/sweeps'
            && $request->hasHeader('Idempotency-Key', $sweepReference)));
        Http::assertNotSent(fn (Request $request) => str_starts_with($request->url(), 'https://custody.example/'));

        $this->sendCallback(['type' => 'sweep', 'reference' => $sweepReference, 'status' => 'completed', 'network' => $network, 'address' => $destination,
            'transaction_hash' => str_repeat('e', 64)])->assertNoContent();
        $this->getJson('/api/v1/wallet/entries/'.$order['wallet_entry_id'], $headers)->assertOk()->assertJsonPath('data.status', 'completed');
        $this->assertSame('completed', Deposit::query()->sole()->sweep_status);
        $this->assertSame(13500, $user->fresh()->balance_cents);
        $this->assertDatabaseCount('wallet_entries', 2);
    }

    public function test_administrator_can_open_payment_resources_and_add_a_contract(): void
    {
        $admin = Administrator::query()->create(['name' => 'Payments Operator', 'email' => 'operator@example.test', 'password' => 'local-password']);
        $this->actingAs($admin, 'admin');
        foreach (['payment-networks', 'deposit-methods', 'deposit-addresses', 'deposits', 'withdrawal-settings', 'withdrawals'] as $page) {
            $this->get('/admin/payments/'.$page)->assertOk();
        }

        Livewire::test(ManageDepositMethods::class)
            ->callAction(TestAction::make('create'), data: [
                'token' => 'USDT', 'network' => 'BEP20', 'contract' => '0x'.str_repeat('A', 40), 'confirmations' => 12, 'enabled' => true,
            ])
            ->assertHasNoActionErrors();
        $this->assertDatabaseHas('deposit_methods', ['contract' => '0x'.str_repeat('a', 40)]);
    }

    public function test_administrator_can_delete_unused_deposit_configuration_and_recreate_the_network(): void
    {
        $admin = Administrator::query()->create(['name' => 'Payment Config Operator', 'email' => 'config@example.test', 'password' => 'local-password']);
        $this->actingAs($admin, 'admin');
        $network = PaymentNetwork::query()->findOrFail('BEP20');
        $method = DepositMethod::query()->create([
            'token' => 'USDT', 'network' => $network->code, 'contract' => '0x'.str_repeat('a', 40), 'confirmations' => 12,
        ]);

        Livewire::test(ManagePaymentNetworks::class)->callAction(TestAction::make('delete')->table($network))
            ->assertNotified('无法删除充值网络');
        $this->assertModelExists($network);

        Livewire::test(ManageDepositMethods::class)->callAction(TestAction::make('delete')->table($method))
            ->assertNotified('充值代币合约已删除');
        $this->assertModelMissing($method);

        Livewire::test(ManagePaymentNetworks::class)->callAction(TestAction::make('delete')->table($network))
            ->assertNotified('充值网络已删除');
        $this->assertModelMissing($network);

        Livewire::test(ManagePaymentNetworks::class)->callAction(TestAction::make('create'), data: [
            'code' => 'BEP20', 'enabled' => false, 'sweep_address' => '0x'.str_repeat('B', 40),
        ])->assertHasNoActionErrors();
        $this->assertDatabaseHas('payment_networks', ['code' => 'BEP20', 'enabled' => false, 'sweep_address' => '0x'.str_repeat('b', 40)]);
    }

    public function test_deposit_configuration_deletion_preserves_existing_checks_and_addresses(): void
    {
        $admin = Administrator::query()->create(['name' => 'Payment Config Operator', 'email' => 'config@example.test', 'password' => 'local-password']);
        $this->actingAs($admin, 'admin');
        $network = PaymentNetwork::query()->findOrFail('BEP20');
        $method = DepositMethod::query()->create([
            'token' => 'USDT', 'network' => $network->code, 'contract' => '0x'.str_repeat('a', 40), 'confirmations' => 12,
        ]);
        $address = DepositAddress::query()->create([
            'user_id' => User::factory()->create()->id, 'network' => $network->code, 'address' => '0x'.str_repeat('b', 40),
        ]);
        $check = \App\Models\DepositCheck::query()->create([
            'deposit_method_id' => $method->id, 'deposit_address_id' => $address->id, 'credit_cursor' => 0,
            'expires_at' => now()->addMinute(),
        ]);

        Livewire::test(ManageDepositMethods::class)->callAction(TestAction::make('delete')->table($method))
            ->assertNotified('无法删除充值代币合约');
        $this->assertModelExists($method);
        $this->assertModelExists($check);

        $check->delete();
        $method->delete();
        Livewire::test(ManagePaymentNetworks::class)->callAction(TestAction::make('delete')->table($network))
            ->assertNotified('无法删除充值网络');
        $this->assertModelExists($address);
        $this->assertModelExists($network);
    }

    private function createPayoutAccount(string $network, string $address): void
    {
        \App\Models\PayoutAccount::query()->create(['network' => $network, 'token' => 'USDT', 'address' => $address,
            'enabled' => true, 'is_default' => true, 'signing_account' => 'test-signer']);
    }

    public function test_payout_timeout_cannot_redispatch_and_confirmed_failure_refunds_once(): void
    {
        $this->configureGateway();
        Http::fake(['https://gateway.example/payouts' => Http::response([], 202)]);
        $address = '0x'.str_repeat('a', 40);
        $this->createPayoutAccount('BEP20', '0x'.str_repeat('b', 40));
        $user = User::factory()->create(['balance_cents' => 10000, 'payout_address' => $address]);
        WithdrawalSetting::query()->findOrFail(1)->update(['enabled' => true, 'minimum_cents' => 1000, 'fee_cents' => 200]);
        $payments = app(Payments::class);
        $order = $payments->requestWithdrawal($user->id, 4000, $address, 200, 'timeout-test')['withdrawal'];
        $payments->approve($order->id);
        $this->artisan('payments:dispatch')->assertSuccessful();
        $this->travel(6)->minutes();
        $this->artisan('payments:dispatch')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertSame('verify', $order->fresh()->status);
        $this->assertSame(6000, $user->fresh()->balance_cents);
        $callback = ['type' => 'payout', 'reference' => 'withdrawal:'.$order->id, 'status' => 'failed',
            'address' => $address, 'amount_cents' => 3800, 'failure_reason' => 'Confirmed failed'];
        $this->sendCallback($callback)->assertNoContent();
        $this->sendCallback($callback)->assertNoContent();
        $this->assertSame(10000, $user->fresh()->balance_cents);
        $this->assertDatabaseCount('wallet_entries', 2);
    }

    public function test_self_hosted_custody_provisions_one_private_address_per_member_and_network(): void
    {
        $this->configureGateway();
        config(['payments.custody_url' => 'https://custody.example', 'payments.custody_token' => 'isolated-test-credential']);
        Http::preventStrayRequests();

        $member = User::factory()->create();
        $bep = '0x'.str_repeat('5', 40);
        $tron = 'TXLAQ63Xg1NAzckPwKHvzw7CSEmLMEqcdj';
        foreach ([
            ['BEP20', 'USDT', '0x'.str_repeat('3', 40)],
            ['TRC20', 'USDT', 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t'],
        ] as [$network, $token, $contract]) {
            PaymentNetwork::query()->whereKey($network)->update(['enabled' => true]);
            DepositMethod::query()->create(compact('network', 'token', 'contract') + ['enabled' => true, 'confirmations' => 1]);
        }

        Http::fake(['https://custody.example/addresses' => fn (Request $request) => Http::response([
            'address' => $request['network'] === 'BEP20' ? $bep : $tron,
            'key_reference' => $request['network'] === 'BEP20' ? 'key_opaque_bep20' : 'key_opaque_trc20',
        ])]);
        $this->withToken($member->issueApiToken());

        foreach ([['BEP20', 'USDT', $bep], ['BEP20', 'USDT', $bep], ['TRC20', 'USDT', $tron]] as [$network, $token, $address]) {
            $this->postJson('/api/v1/deposits/address', compact('network', 'token'))->assertOk()
                ->assertExactJson(['data' => compact('network', 'token', 'address')]);
        }
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request['member_reference'] === (string) $member->id
            && $request->hasHeader('Idempotency-Key', "address:BEP20:{$member->id}"));
        $this->assertDatabaseHas('deposit_addresses', ['user_id' => $member->id, 'network' => 'BEP20', 'custody_key_reference' => 'key_opaque_bep20']);
        $this->assertArrayNotHasKey('custody_key_reference', DepositAddress::query()->firstOrFail()->toArray());
    }

    public function test_self_hosted_sweep_verifies_an_existing_address_and_never_deducts_platform_fees(): void
    {
        $this->configureGateway();
        config(['payments.custody_url' => 'https://custody.example', 'payments.custody_token' => 'isolated-test-credential']);
        $member = User::factory()->create();
        $address = '0x'.str_repeat('1', 40);
        $destination = '0x'.str_repeat('2', 40);
        $contract = '0x'.str_repeat('3', 40);
        PaymentNetwork::query()->whereKey('BEP20')->update(['enabled' => true, 'sweep_address' => $destination]);
        DepositMethod::query()->create(['token' => 'USDT', 'network' => 'BEP20', 'contract' => $contract, 'confirmations' => 1, 'enabled' => true]);
        $source = DepositAddress::query()->create(['user_id' => $member->id, 'network' => 'BEP20', 'address' => $address]);
        $this->sendCallback(['type' => 'deposit', 'network' => 'BEP20', 'token' => 'USDT', 'contract' => $contract,
            'address' => $address, 'transaction_hash' => str_repeat('c', 64), 'transfer_index' => 0, 'amount' => '91.25', 'confirmations' => 1,
        ])->assertNoContent();
        Http::preventStrayRequests();
        Http::fake([
            'https://custody.example/addresses/resolve' => Http::sequence()
                ->push(['address' => $destination, 'key_reference' => 'key_opaque_wrong'])
                ->push(['address' => $address, 'key_reference' => 'key_opaque_existing']),
            'https://custody.example/sweeps' => Http::response(['status' => 'waiting_fee'], 202),
        ]);

        $this->withToken($member->issueApiToken())->postJson('/api/v1/deposits/address', ['token' => 'USDT', 'network' => 'BEP20'])
            ->assertOk()->assertJsonPath('data.address', $address);
        $this->artisan('payments:dispatch')->assertSuccessful();
        Http::assertNothingSent();

        $admin = Administrator::query()->create(['name' => 'Sweep Operator', 'email' => 'sweep-owner@example.test', 'password' => 'test-password']);
        $totp = app(Google2FA::class);
        $secret = $totp->generateSecretKey();
        $admin->saveAppAuthenticationSecret($secret);
        $sweeper = app(ManualSweep::class);
        $preview = $sweeper->snapshot('BEP20', 'USDT');
        $sweeper->submit($admin, 'BEP20', 'USDT', $preview['fingerprint'], $totp->getCurrentOtp($secret));
        $this->assertSame('custody', Deposit::query()->sole()->sweep_signer);

        $this->artisan('payments:dispatch')->assertSuccessful();
        $this->assertNull($source->fresh()->custody_key_reference);
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/sweeps'));
        $this->travel(6)->minutes();
        $this->artisan('payments:dispatch')->assertSuccessful();
        $deposit = Deposit::query()->sole();
        $reference = "sweep:{$deposit->id}:1";
        $this->assertSame('waiting_fee', $deposit->sweep_status);
        $this->assertSame('key_opaque_existing', $source->fresh()->custody_key_reference);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://custody.example/sweeps'
            && $request->hasHeader('Idempotency-Key', $reference)
            && $request['key_reference'] === 'key_opaque_existing' && $request['fee_payer'] === 'platform'
            && $request['amount'] === '91.25' && $request['address'] === $destination);
        $this->sendCallback(['type' => 'sweep', 'reference' => $reference, 'status' => 'completed', 'network' => 'BEP20',
            'address' => $destination, 'transaction_hash' => str_repeat('e', 64),
        ])->assertNoContent();
        $this->assertSame(9125, $member->fresh()->balance_cents);
        $this->assertDatabaseCount('wallet_entries', 1);
    }

    public function test_nile_callback_credits_and_sweeps_through_the_existing_backend_workflow(): void
    {
        $this->configureGateway();
        config(['payments.custody_url' => 'https://custody.example', 'payments.custody_token' => 'isolated-test-credential']);
        $member = User::factory()->create();
        $address = 'TA4NwJZq1sUP6H5mpK95pFoVzNZqve3A1k';
        $destination = 'TJ5zVv4xD2c4EDK3MgygRJQ99w9xRpFWQg';
        $contract = 'TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf';
        PaymentNetwork::query()->whereKey('TRC20')->update(['enabled' => true, 'sweep_address' => $destination]);
        DepositMethod::query()->create([
            'token' => 'USDT', 'network' => 'TRC20', 'contract' => $contract, 'confirmations' => 2, 'enabled' => true,
        ]);
        DepositAddress::query()->create([
            'user_id' => $member->id, 'network' => 'TRC20', 'address' => $address,
            'custody_key_reference' => 'key_isolated_nile_wallet',
        ]);

        $event = [
            'type' => 'deposit', 'network' => 'TRC20', 'token' => 'USDT', 'contract' => $contract,
            'address' => $address, 'transaction_hash' => str_repeat('a', 64), 'transfer_index' => 0,
            'amount' => '12.5', 'confirmations' => 1,
        ];
        $this->sendCallback($event)->assertNoContent();
        $this->assertSame(0, $member->fresh()->balance_cents);
        $event['confirmations'] = 2;
        $this->sendCallback($event)->assertNoContent();
        $this->sendCallback($event)->assertNoContent();
        $this->assertSame(1250, $member->fresh()->balance_cents);

        Http::preventStrayRequests();
        Http::fake(['https://custody.example/sweeps' => Http::response([], 202)]);
        $admin = Administrator::query()->create(['name' => 'Nile Operator', 'email' => 'nile-operator@example.test', 'password' => 'test-password']);
        $totp = app(Google2FA::class);
        $secret = $totp->generateSecretKey();
        $admin->saveAppAuthenticationSecret($secret);
        $sweep = app(ManualSweep::class);
        $preview = $sweep->snapshot('TRC20', 'USDT');
        $sweep->submit($admin, 'TRC20', 'USDT', $preview['fingerprint'], $totp->getCurrentOtp($secret));
        $this->artisan('payments:dispatch')->assertSuccessful();
        $reference = 'sweep:'.Deposit::query()->sole()->id.':1';
        Http::assertSent(fn (Request $request) => $request->hasHeader('Idempotency-Key', $reference)
            && $request['network'] === 'TRC20' && $request['fee_payer'] === 'platform' && $request['amount'] === '12.5');
        $this->sendCallback([
            'type' => 'sweep', 'reference' => $reference, 'status' => 'completed', 'network' => 'TRC20',
            'address' => $destination, 'transaction_hash' => str_repeat('b', 64),
        ])->assertNoContent();
        $this->assertSame('completed', Deposit::query()->sole()->sweep_status);
        $this->assertSame(1250, $member->fresh()->balance_cents);
        $this->assertDatabaseCount('wallet_entries', 1);
    }


    public function test_funded_sweep_waits_for_split_key_authorization_and_reuses_the_batch(): void
    {
        $this->configureGateway();
        config(['payments.custody_url' => 'https://custody.example', 'payments.custody_token' => 'isolated-test-credential']);
        $member = User::factory()->create();
        $from = '0x'.str_repeat('1', 40);
        $destination = '0x'.str_repeat('2', 40);
        $contract = '0x'.str_repeat('3', 40);
        $payer = '0x'.str_repeat('4', 40);
        PaymentNetwork::query()->whereKey('BEP20')->update(['enabled' => true, 'sweep_address' => $destination]);
        DepositMethod::query()->create(['token' => 'USDT', 'network' => 'BEP20', 'contract' => $contract, 'confirmations' => 1, 'enabled' => true]);
        DepositAddress::query()->create(['user_id' => $member->id, 'network' => 'BEP20', 'address' => $from, 'custody_key_reference' => 'key_sweep_fixture']);
        $account = PayoutAccount::query()->create(['token' => 'USDT', 'network' => 'BEP20', 'address' => $payer,
            'enabled' => true, 'is_default' => true, 'uses_split_key' => true, 'signing_account' => 'payout-key:BEP20:'.$payer]);
        $this->sendCallback(['type' => 'deposit', 'network' => 'BEP20', 'token' => 'USDT', 'contract' => $contract, 'address' => $from,
            'transaction_hash' => str_repeat('8', 64), 'transfer_index' => 0, 'amount' => '12.5', 'confirmations' => 1])->assertNoContent();
        $this->sendCallback(['type' => 'deposit', 'network' => 'BEP20', 'token' => 'USDT', 'contract' => $contract, 'address' => $from,
            'transaction_hash' => str_repeat('9', 64), 'transfer_index' => 0, 'amount' => '0.001', 'confirmations' => 1])->assertNoContent();
        $admin = Administrator::query()->create(['name' => 'Sweep Operator', 'email' => 'sweep-funding@example.test', 'password' => 'test-password']);
        $this->actingAs($admin, 'admin');
        Http::preventStrayRequests();
        Http::fake([
            'https://custody.example/sweep-funding/authorize' => Http::sequence()
                ->push(['error' => 'payout_key_mismatch'], 422)->push(['status' => 'authorized'], 202),
            'https://custody.example/sweep-funding/status' => Http::response(['jobs' => []]),
            'https://custody.example/sweeps' => Http::response(['status' => 'queued'], 202),
        ]);

        $page = Livewire::test(SweepDetails::class, ['network' => 'BEP20', 'token' => 'USDT'])
            ->assertSee($payer)->assertSee('确认归集')->call('confirm', 'invalid-test-suffix')
            ->assertSee('密钥与手续费分发地址不匹配');
        $batch = DB::table('sweep_batches')->sole();
        $this->assertSame($account->id, $batch->fee_account_id);
        $this->assertNull($batch->fee_authorized_at);
        $this->artisan('payments:dispatch')->assertSuccessful();
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/sweeps'));

        $page->call('confirm', 'valid-test-suffix')->assertSet('batchId', $batch->id);
        $this->assertDatabaseCount('sweep_batches', 1);
        $this->assertNotNull(DB::table('sweep_batches')->sole()->fee_authorized_at);
        $this->artisan('payments:dispatch')->assertSuccessful();
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/sweeps')
            && $request['funding_batch'] === 'sweep-batch:'.$batch->id && $request['fee_payer'] === 'payout_account'
            && $request['source_address'] === $from && $request['address'] === $destination && ! isset($request['key_suffix'])
            && array_column($request['credits'], 'amount') === ['12.5', '0.001']);
        $this->assertCount(1, Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/sweeps')));
        $leader = Deposit::query()->oldest('id')->firstOrFail();
        $this->sendCallback(['type' => 'sweep', 'reference' => "sweep:{$leader->id}:1", 'status' => 'failed',
            'network' => 'BEP20', 'address' => $destination])->assertNoContent();
        $this->sendCallback(['type' => 'deposit', 'network' => 'BEP20', 'token' => 'USDT', 'contract' => $contract, 'address' => $from,
            'transaction_hash' => str_repeat('4', 64), 'transfer_index' => 0, 'amount' => '1', 'confirmations' => 1])->assertNoContent();
        $page->call('retryAddress', $leader->id)->assertSuccessful();
        $this->artisan('payments:dispatch')->assertSuccessful();
        Http::assertSent(fn (Request $request) => $request->hasHeader('Idempotency-Key', "sweep:{$leader->id}:2")
            && array_column($request['credits'], 'amount') === ['12.5', '0.001', '1']);
        $hash = str_repeat('a', 64);
        $this->sendCallback(['type' => 'sweep', 'reference' => "sweep:{$leader->id}:2", 'status' => 'completed',
            'network' => 'BEP20', 'address' => $destination, 'transaction_hash' => $hash, 'actual_amount' => '25.25'])->assertNoContent();
        $this->assertSame([$hash, $hash, $hash], Deposit::query()->orderBy('id')->pluck('sweep_transaction_hash')->all());
        $this->assertSame('25.25', $leader->fresh()->sweep_actual_amount);
        $this->assertSame('25.25', app(ManualSweep::class)->settledTotal(Deposit::all()));

        $this->sendCallback(['type' => 'deposit', 'network' => 'BEP20', 'token' => 'USDT', 'contract' => $contract, 'address' => $from,
            'transaction_hash' => str_repeat('5', 64), 'transfer_index' => 0, 'amount' => '3', 'confirmations' => 1])->assertNoContent();
        $late = Deposit::query()->latest('id')->firstOrFail();
        $late->forceFill(['sweep_leader_id' => $late->id, 'sweep_batch_id' => $batch->id, 'sweep_status' => 'sending', 'sweep_destination' => $destination])->save();
        $this->sendCallback(['type' => 'sweep', 'reference' => "sweep:{$late->id}:1", 'status' => 'empty',
            'network' => 'BEP20', 'address' => $destination, 'actual_amount' => '0'])->assertNoContent();
        $this->assertNull($late->fresh()->sweep_transaction_hash);
        $this->assertSame('0', $late->fresh()->sweep_actual_amount);
        $this->assertSame('25.25', app(ManualSweep::class)->settledTotal(Deposit::all()));
        $this->assertDatabaseCount('wallet_entries', 3);
    }

    public function test_sweep_cannot_be_submitted_without_a_signing_service(): void
    {
        config([
            'payments.gateway_url' => null, 'payments.gateway_token' => null,
            'payments.custody_url' => 'https://custody.example', 'payments.custody_token' => null,
        ]);
        $admin = Administrator::query()->create(['name' => 'Sweep Operator', 'email' => 'sweep-gate@example.test', 'password' => 'test-password']);

        try {
            app(ManualSweep::class)->submit($admin, 'BEP20', 'USDT', 'preview-fingerprint', '123456');
            $this->fail('A sweep was accepted without a configured signer.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertSame(['签名服务未就绪，归集尚未发起。'], $exception->errors()['totp']);
        }

        $this->assertDatabaseCount('sweep_batches', 0);
    }

    public function test_funds_navigation_only_lists_the_four_business_sections(): void
    {
        $admin = Administrator::query()->create(['name' => 'Funds Operator', 'email' => 'funds-layout@example.test', 'password' => 'test-password']);
        $response = $this->actingAs($admin, 'admin')->get('/admin/payments/deposits')->assertOk()
            ->assertSee('收款配置')->assertSee('会员充值地址');
        preg_match('/id="admin-pro-layout-data" hidden data-layout="([^"]+)"/', $response->getContent(), $matches);
        $navigation = json_decode(html_entity_decode($matches[1] ?? '', ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
        $funds = collect($navigation['groups'])->firstWhere('label', '资金管理');
        $this->assertSame(['收款管理', '出款管理', '资金明细', '资金归集'], array_column($funds['items'], 'label'));
        $this->get('/admin/payments/withdrawals')->assertOk()->assertSee('付款账户')->assertSee('出款配置')
            ->assertSee(\App\Filament\Resources\Payments\PayoutAccountResource::getUrl())
            ->assertSee(\App\Filament\Resources\Payments\WithdrawalSettingResource::getUrl());
        $this->get('/admin/sweep-funds')->assertOk()->assertSee('归集配置');
        Livewire::test(SweepFunds::class)->callAction('configureSweep', data: [
            'network' => 'TRC20', 'address' => '0x'.str_repeat('4', 40),
        ])->assertHasActionErrors(['address']);
        Livewire::test(SweepFunds::class)->callAction('configureSweep', data: [
            'network' => 'BEP20', 'address' => '0x'.str_repeat('4', 40),
        ])->assertHasNoActionErrors();
        $this->assertSame('0x'.str_repeat('4', 40), PaymentNetwork::query()->findOrFail('BEP20')->sweep_address);
    }


    private function configureGateway(): void
    {
        config(['payments.gateway_url' => 'https://gateway.example', 'payments.gateway_token' => 'test-token', 'payments.webhook_secret' => str_repeat('a', 32)]);
        Http::preventStrayRequests();
    }

    private function sendCallback(array $event): TestResponse
    {
        $body = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp = (string) now()->timestamp;

        return $this->call('POST', '/api/v1/payments/callback', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_PAYMENT_TIMESTAMP' => $timestamp,
            'HTTP_X_PAYMENT_SIGNATURE' => hash_hmac('sha256', $timestamp.'.'.$body, config('payments.webhook_secret')),
        ], $body);
    }
}
