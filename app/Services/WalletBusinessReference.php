<?php

namespace App\Services;

use App\Filament\Resources\Payments\DepositResource;
use App\Filament\Resources\Payments\WithdrawalResource;
use App\Filament\Resources\RentalApplicationResource;
use App\Filament\Resources\ShopItemResource;
use App\Models\Deposit;
use App\Models\RentalApplication;
use App\Models\ShopItem;
use App\Models\ShopOrder;
use App\Models\WalletEntry;
use App\Models\Withdrawal;

class WalletBusinessReference
{
    public function resolve(WalletEntry $entry): array
    {
        $referenceId = (int) explode(':', $entry->reference)[0];
        [$record, $resource, $filter] = match ($entry->type) {
            'deposit' => [Deposit::query()->where('wallet_entry_id', $entry->id)->first(), DepositResource::class, null],
            'withdrawal', 'withdrawal_refund' => [Withdrawal::query()->where($entry->type === 'withdrawal' ? 'wallet_entry_id' : 'refund_wallet_entry_id', $entry->id)->first(), WithdrawalResource::class, ['status' => ['value' => null]]],
            'rental' => [RentalApplication::query()->where('user_id', $entry->user_id)->find($referenceId), RentalApplicationResource::class, ['status' => ['value' => null]]],
            'shop_purchase' => [ShopOrder::query()->where('user_id', $entry->user_id)->find($referenceId), ShopItemResource::class, null],
            'shop_pickup' => [ShopItem::query()->whereHas('shopOrder', fn ($query) => $query->where('user_id', $entry->user_id))->find($referenceId), ShopItemResource::class, null],
            default => [null, null, null],
        };
        if (! $record || ! $resource) {
            return ['label' => $entry->reference, 'url' => null];
        }

        return [
            'label' => $record->order_no,
            'url' => $resource::canAccess()
                ? $resource::getUrl('index', ['tableSearch' => $record->order_no, 'tableFilters' => $filter]) : null,
        ];
    }
}
