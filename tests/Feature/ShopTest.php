<?php

namespace Tests\Feature;

use App\Models\Administrator;
use App\Models\InvitationTier;
use App\Filament\Resources\ShopItemResource\Pages\DeliverShopItem;
use App\Filament\Resources\ShopItemResource\Pages\ListShopItems;
use App\Models\ShopItem;
use App\Models\RentalAccount;
use App\Models\RentalApplication;
use App\Models\RentalProject;
use App\Models\User;
use App\Services\BusinessCalendar;
use App\Services\ShopWorkflow;
use App\Services\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class ShopTest extends TestCase
{
    use RefreshDatabase;

    public function test_successful_purchases_qualify_once_per_direct_invitee_and_can_be_claimed(): void
    {
        $inviter = User::factory()->create();
        $friend = User::factory()->create(['inviter_id' => $inviter->id]);
        $tier = InvitationTier::create(['kind' => 'purchase', 'position' => 1, 'target' => 1, 'reward_cents' => 500]);
        $project = RentalProject::query()->create([
            'name' => 'Purchase', 'application_fields' => [], 'daily_cents' => 100, 'sale_price_cents' => 100,
            'pickup_fee_cents' => 0,
        ]);
        app(Wallet::class)->credit($friend->id, 500, 'deposit', 'deposit-fixture');
        $quote = ['project_id' => $project->id, 'quantity' => 2, 'unit_price_cents' => 100, 'pickup_fee_cents' => 0];
        app(ShopWorkflow::class)->purchase($friend, $quote);
        app(ShopWorkflow::class)->purchase($friend, $quote);

        $this->assertDatabaseCount('invitation_qualifications', 1);
        $this->withToken($inviter->issueApiToken())->getJson('/api/v1/activities/invite-tasks')->assertOk()
            ->assertJsonPath('data.purchase.status', 'claimable')->assertJsonPath('data.rental.status', 'unconfigured');
        $this->postJson('/api/v1/activities/invite-tasks/purchase/claim', ['tier_id' => $tier->id])
            ->assertOk()->assertJsonPath('data.credited_cents', 500);
        $this->assertSame(500, $inviter->refresh()->balance_cents);
    }

    public function test_shop_rental_switch_blocks_rental_but_allows_purchase_and_pickup(): void
    {
        $member = User::factory()->create();
        app(Wallet::class)->credit($member->id, 500, 'deposit', 'fixture');
        $project = RentalProject::query()->create([
            'name' => 'Pickup only', 'is_open' => true, 'shop_rental_enabled' => false, 'application_fields' => [],
            'sale_price_cents' => 100, 'pickup_fee_cents' => 50, 'daily_cents' => 10, 'days' => 5,
        ]);

        $this->withToken($member->issueApiToken());
        $this->getJson('/api/v1/shop/products')->assertOk()->assertJsonPath('data.0.can_rent', false);
        $items = $this->withHeader('Idempotency-Key', 'buy-pickup-only')->postJson('/api/v1/shop/orders', [
            'project_id' => $project->id, 'quantity' => 2, 'unit_price_cents' => 100, 'pickup_fee_cents' => 50,
        ])->assertCreated()->assertJsonPath('data.can_rent', false)->json('data.item_ids');

        $this->getJson('/api/v1/shop/orders')->assertOk()->assertJsonPath('data.0.can_rent', false);
        $item = $this->getJson('/api/v1/shop/items/'.$items[0])->assertOk()->assertJsonPath('data.can_rent', false)->json('data');
        $rent = ['daily_cents' => $item['daily_cents'], 'days' => $item['days'], 'terms_version' => $item['terms']['version'], 'terms_accepted' => true];
        $this->withHeader('Idempotency-Key', 'rent-disabled')->postJson('/api/v1/shop/items/'.$items[0].'/rent', $rent)
            ->assertConflict()->assertJsonPath('code', 'project_closed');
        $this->assertDatabaseCount('rental_applications', 0);
        $this->withHeader('Idempotency-Key', 'pickup-enabled')->postJson('/api/v1/shop/items/'.$items[0].'/pickup')
            ->assertOk()->assertJsonPath('data.balance_cents', 250);

        $project->update(['shop_rental_enabled' => true]);
        $this->getJson('/api/v1/shop/items/'.$items[1])->assertOk()->assertJsonPath('data.can_rent', true);
        $this->withHeader('Idempotency-Key', 'rent-enabled')->postJson('/api/v1/shop/items/'.$items[1].'/rent', $rent)->assertCreated();
    }

    public function test_shop_purchases_rent_or_take_delivery_per_account(): void
    {
        $this->travelTo(now()->parse('2026-12-01T16:10:00Z'));
        $member = User::factory()->create();
        app(Wallet::class)->credit($member->id, 15000, 'deposit', 'fixture');
        $project = RentalProject::query()->create(['name' => '账号项目', 'is_open' => true, 'application_fields' => [['key' => 'account', 'label' => '账号', 'type' => 'text']],
            'cost_cents' => 11000, 'sale_price_cents' => 4000, 'pickup_fee_cents' => 2500, 'daily_cents' => 300, 'days' => 5]);
        RentalProject::query()->create(['name' => '仅供出租', 'is_open' => true, 'application_fields' => [], 'daily_cents' => 300, 'days' => 5]);
        $this->withToken($member->issueApiToken());
        $this->getJson('/api/v1/shop/products')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.unit_price_cents', 4000);

        $purchase = ['project_id' => $project->id, 'quantity' => 3, 'unit_price_cents' => 4000, 'pickup_fee_cents' => 2500];
        $this->withHeader('Idempotency-Key', 'buy-stale-price')->postJson('/api/v1/shop/orders', array_replace($purchase, ['unit_price_cents' => 1]))
            ->assertConflict()->assertJsonPath('code', 'shop_quote_changed');
        $this->withHeader('Idempotency-Key', 'buy-test-order');
        $receipt = $this->postJson('/api/v1/shop/orders', $purchase)->assertCreated()->assertJsonPath('data.balance_cents', 3000)->json('data');
        $ids = $receipt['item_ids'];
        $this->assertMatchesRegularExpression('/^GM-261202-[23456789ABCDEFGHJKMNPQRSTUVWXYZ]{6}$/D', $receipt['order_no']);
        $this->postJson('/api/v1/shop/orders', $purchase)->assertCreated()->assertJsonPath('data.item_ids', $ids)->assertJsonPath('data.order_no', $receipt['order_no']);
        $this->assertDatabaseCount('shop_orders', 1);
        $this->assertDatabaseCount('shop_items', 3);
        $this->assertDatabaseHas('shop_items', ['id' => $ids[0], 'state' => 'owned', 'delivery_details' => null]);

        $this->travel(29)->days();
        $item = $this->getJson('/api/v1/shop/items/'.$ids[0])->assertOk()->json('data');
        $this->assertSame([['key' => 'account', 'label' => '账号']], $item['fields']);
        $this->assertArrayNotHasKey('account_data', $item);
        $numbers = ShopItem::query()->pluck('order_no')->all();
        $this->assertCount(4, array_unique([$receipt['order_no'], ...$numbers]));
        foreach ($numbers as $number) {
            $this->assertMatchesRegularExpression('/^GM-261202-[23456789ABCDEFGHJKMNPQRSTUVWXYZ]{6}$/D', $number);
        }
        $this->getJson('/api/v1/shop/orders?order_no='.$receipt['order_no'])->assertOk()->assertJsonCount(3, 'data');
        $this->getJson('/api/v1/shop/orders?order_no='.$item['order_no'])->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $ids[0]);
        $legacy = 'AIAbcD1234xyZ5';
        DB::table('order_numbers')->insert(['number' => $legacy]);
        DB::table('shop_items')->where('id', $ids[2])->update(['order_no' => $legacy]);
        $this->getJson('/api/v1/shop/orders?order_no='.$legacy)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_no', $legacy)->assertJsonPath('data.0.purchase_order_no', $receipt['order_no']);
        $start = ['daily_cents' => $item['daily_cents'], 'days' => $item['days'], 'terms_version' => $item['terms']['version'], 'terms_accepted' => true];
        $rentalId = $this->withServerVariables(['REMOTE_ADDR' => '2001:4860:4860::8888'])
            ->withHeader('Idempotency-Key', 'rent-unit-one')->postJson('/api/v1/shop/items/'.$ids[0].'/rent', $start)
            ->assertCreated()->json('data.rental_id');
        $rental = RentalApplication::query()->findOrFail($rentalId);
        $this->assertMatchesRegularExpression('/^ZL-261231-[23456789ABCDEFGHJKMNPQRSTUVWXYZ]{6}$/D', $rental->order_no);
        $this->getJson('/api/v1/rentals/applications?order_no='.$rental->order_no)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.order_no', $rental->order_no);
        $this->assertSame(4000, $rental->cost_cents);
        $this->assertSame('active', $rental->status);
        $this->assertSame('2001:4860:4860::8888', $rental->submission_ip);
        $this->assertSame('US', $rental->submission_country);
        $this->assertEquals(BusinessCalendar::firstPayout(now()), $rental->next_payout_at);
        $this->withHeader('Idempotency-Key', 'pickup-unit-one')->postJson('/api/v1/shop/items/'.$ids[0].'/pickup')->assertConflict();
        $this->withHeader('Idempotency-Key', 'pickup-unit-two')->postJson('/api/v1/shop/items/'.$ids[1].'/pickup')
            ->assertOk()->assertJsonPath('data.balance_cents', 500);
        $this->postJson('/api/v1/shop/items/'.$ids[2].'/pickup')->assertConflict()->assertJsonPath('code', 'idempotency_conflict');
        $this->withHeader('Idempotency-Key', 'pickup-unit-three')->postJson('/api/v1/shop/items/'.$ids[2].'/pickup')
            ->assertConflict()->assertJsonPath('code', 'insufficient_balance');

        $this->travel(7)->days();
        $this->withToken($member->issueApiToken());
        $this->artisan('rental:settle')->expectsOutput('5 payouts posted.')->assertSuccessful();
        $this->getJson('/api/v1/shop/orders?status=rental_ended')->assertOk()->assertJsonPath('data.0.id', $ids[0]);
        $this->getJson('/api/v1/shop/orders?status=expired')->assertOk()->assertJsonPath('data.0.id', $ids[2]);
        $this->withHeader('Idempotency-Key', 'expired-unit-rent')->postJson('/api/v1/shop/items/'.$ids[2].'/rent', $start)->assertConflict();
        $this->getJson('/api/v1/shop/items/'.$ids[1].'/delivery')->assertNotFound();

        $administrator = Administrator::query()->create(['name' => 'Test', 'email' => 'shop-admin@example.test', 'password' => 'fixture-password']);
        $this->actingAs($administrator, 'admin');
        Livewire::test(ListShopItems::class)->searchTable($legacy)
            ->assertCanSeeTableRecords([ShopItem::query()->findOrFail($ids[2])])
            ->assertCanNotSeeTableRecords([ShopItem::query()->findOrFail($ids[0])]);
        $rental->update(['account_email' => 'delivery@gmail.com', 'mailbox_provider' => 'gmail',
            'mailbox_credentials' => ['app_password' => 'sample-password']]);
        $account = RentalAccount::register($rental, null);
        $deliveryForm = Livewire::test(DeliverShopItem::class, ['record' => $ids[1]]);
        $select = $deliveryForm->invade()->form->getComponent('rental_account_id');
        $this->assertSame([$account->id => $account->email], $select->getSearchResults('livery'));
        $this->assertSame([], $select->getSearchResults('missing'));
        $deliveryForm->fillForm([
            'rental_account_id' => $account->id, 'notes' => '<p><strong>First note</strong></p><p>Second note</p>',
        ])->call('save')->assertHasNoErrors();
        $this->assertSame('picked_up', $account->refresh()->status);
        $this->assertDatabaseHas('shop_items', ['id' => $ids[1], 'state' => 'delivered', 'rental_account_id' => $account->id]);
        $raw = DB::table('shop_items')->where('id', $ids[1])->value('delivery_details');
        $this->assertStringNotContainsString('delivery@gmail.com', $raw);
        $this->assertStringNotContainsString('sample-password', $raw);
        $this->getJson('/api/v1/shop/items/'.$ids[1].'/delivery')->assertOk()
            ->assertHeaderContains('Cache-Control', 'no-store')
            ->assertJsonPath('data.email', 'delivery@gmail.com')
            ->assertJsonPath('data.app_password', 'sample-password')
            ->assertJsonPath('data.notes', "First note\nSecond note");
        $this->getJson('/api/v1/shop/orders?status=delivered')->assertOk()
            ->assertJsonPath('data.0.id', $ids[1])->assertJsonMissingPath('data.0.app_password');
        $this->withHeader('Idempotency-Key', 'delivered-item-rent')->postJson('/api/v1/shop/items/'.$ids[1].'/rent', $start)->assertConflict();
        $this->withToken(User::factory()->create()->issueApiToken())->getJson('/api/v1/shop/items/'.$ids[1].'/delivery')->assertNotFound();
        $this->getJson('/api/v1/shop/orders?order_no='.$legacy)->assertOk()->assertJsonCount(0, 'data');
    }
}
