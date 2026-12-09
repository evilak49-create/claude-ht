<?php

namespace App\Services;

use App\Models\RentalAccount;
use App\Models\RentalApplication;
use App\Models\RentalProject;
use App\Models\ShopItem;
use App\Models\ShopOrder;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ShopWorkflow
{
    public const MAX_QUANTITY = 100;

    public function __construct(private readonly Wallet $wallet, private readonly ContentCatalog $content,
        private readonly Promotions $promotions) {}

    public function purchase(User $user, array $quote): ShopOrder
    {
        return DB::transaction(function () use ($user, $quote): ShopOrder {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $project = RentalProject::query()->lockForUpdate()->findOrFail($quote['project_id']);
            if (! $project->is_open || ! $project->sale_price_cents || $project->pickup_fee_cents === null) {
                throw new BusinessRule('shop_unavailable', '该商品暂不可购买。');
            }
            if ($project->sale_price_cents !== (int) $quote['unit_price_cents'] || $project->pickup_fee_cents !== (int) $quote['pickup_fee_cents']) {
                throw new BusinessRule('shop_quote_changed', '商品价格或提货费已更新，请重新确认。');
            }

            $firstPurchase = $user->inviter_id && ! ShopOrder::query()->where('user_id', $user->id)->exists();
            $order = ShopOrder::query()->create([
                'user_id' => $user->id, 'rental_project_id' => $project->id,
                'project_name' => $project->name, 'icon_url' => $project->icon_url,
                'unit_price_cents' => $project->sale_price_cents, 'pickup_fee_cents' => $project->pickup_fee_cents,
                'quantity' => (int) $quote['quantity'], 'action_deadline' => CarbonImmutable::now()->addDays(30),
            ]);
            $this->wallet->debit($user->id, $order->unit_price_cents * $order->quantity, 'shop_purchase', (string) $order->id);
            $order->items()->createMany(array_fill(0, $order->quantity, ['state' => 'owned']));
            if ($firstPurchase) {
                $this->promotions->inviteQualified($user, 'purchase');
            }

            return $order->load('items');
        }, 3);
    }

    public function findItem(User $user, int $id): ShopItem
    {
        return ShopItem::query()->whereHas('shopOrder', fn ($query) => $query->where('user_id', $user->id))
            ->with(['shopOrder.rentalProject', 'rentalApplication'])->findOrFail($id);
    }

    private function lockOwnedItem(User $user, int $id): ShopItem
    {
        $item = ShopItem::query()->whereHas('shopOrder', fn ($query) => $query->where('user_id', $user->id))
            ->with('shopOrder')->lockForUpdate()->findOrFail($id);
        if ($item->status() !== 'owned') {
            throw new BusinessRule('shop_item_unavailable', '该账号已过期或已提交其他操作。');
        }

        return $item;
    }

    public function rent(User $user, int $id, array $quote, string $language, ?string $submissionIp = null): ShopItem
    {
        $submissionCountry = IpCountry::resolve($submissionIp);

        return DB::transaction(function () use ($user, $id, $quote, $language, $submissionIp, $submissionCountry): ShopItem {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $item = $this->lockOwnedItem($user, $id);
            $order = $item->shopOrder;
            $project = RentalProject::query()->lockForUpdate()->findOrFail($order->rental_project_id);
            if (! $project->allowsShopRental()) {
                throw new BusinessRule('project_closed', '项目暂未开放。');
            }
            if ($project->daily_cents !== (int) $quote['daily_cents'] || $project->days !== (int) $quote['days']) {
                throw new BusinessRule('project_quote_changed', '项目条件已更新，请重新确认。');
            }
            $terms = $this->content->text('rental.terms', $language);
            if (blank($terms['text']) || $terms['version'] !== (int) $quote['terms_version']) {
                throw new BusinessRule('rental_terms_changed', '租赁条款已更新，请重新阅读并确认。');
            }

            $now = CarbonImmutable::now();
            $firstPayout = BusinessCalendar::firstPayout($now);
            $application = RentalApplication::query()->create([
                'submission_ip' => $submissionIp,
                'submission_country' => $submissionCountry,
                'user_id' => $user->id, 'rental_project_id' => $project->id, 'project_name' => $order->project_name,
                'icon_url' => $order->icon_url, 'cost_cents' => $order->unit_price_cents,
                'daily_cents' => $project->daily_cents, 'days' => $project->days,
                'account_data' => [], 'application_fields' => [], 'terms_version' => $terms['version'], 'terms_snapshot' => $terms['text'],
                'status' => 'active', 'approved_at' => $now, 'next_payout_at' => $firstPayout,
                'expires_at' => $firstPayout->addDays($project->days - 1),
            ]);
            $item->update(['state' => 'rented', 'rental_application_id' => $application->id]);
            if ($user->first_rental_at === null) {
                $user->forceFill(['first_rental_at' => $now])->save();
                app(PromotionTracking::class)->member($user, 'first_rental');
                $this->promotions->inviteQualified($user, 'rental');
            }

            return $this->findItem($user, $id);
        }, 3);
    }

    public function requestPickup(User $user, int $id): ShopItem
    {
        return DB::transaction(function () use ($user, $id): ShopItem {
            User::query()->lockForUpdate()->findOrFail($user->id);
            $item = $this->lockOwnedItem($user, $id);
            $fee = $item->shopOrder->pickup_fee_cents;
            if ($fee > 0) {
                $this->wallet->debit($user->id, $fee, 'shop_pickup', (string) $item->id);
            }
            $item->update(['state' => 'awaiting_delivery', 'pickup_requested_at' => now()]);

            return $this->findItem($user, $id);
        }, 3);
    }

    public function deliver(int $id, int $administratorId, int $accountId, ?string $appPassword, ?string $notes): void
    {
        DB::transaction(function () use ($id, $administratorId, $accountId, $appPassword, $notes): void {
            $item = ShopItem::query()->lockForUpdate()->findOrFail($id);
            if ($item->state !== 'awaiting_delivery') {
                throw new BusinessRule('shop_item_unavailable', '只有待交付的购买记录可以交付。');
            }

            $account = RentalAccount::query()->where('status', 'idle')->find($accountId);
            if (! $account) {
                throw new BusinessRule('shop_delivery_account_unavailable', '该账号已不再闲置，请重新选择。');
            }
            $application = $account->application()->lockForUpdate()->firstOrFail();
            $password = $application->mailbox_credentials['app_password'] ?? $appPassword;
            if (blank($password)) {
                throw new BusinessRule('shop_delivery_details_missing', '请填写交付给会员的应用密码。');
            }
            if (! RentalAccount::query()->whereKey($accountId)->where('status', 'idle')->update(['status' => 'picked_up'])) {
                throw new BusinessRule('shop_delivery_account_unavailable', '该账号已不再闲置，请重新选择。');
            }

            $item->update([
                'state' => 'delivered', 'delivered_at' => now(), 'delivered_by' => $administratorId,
                'rental_account_id' => $accountId,
                'delivery_details' => json_encode(['email' => $account->email, 'app_password' => $password, 'notes' => $notes],
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ]);
        }, 3);
    }
}
