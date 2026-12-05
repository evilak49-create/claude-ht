<?php

namespace App\Filament\Resources\Payments\Pages;

use App\Filament\Resources\Payments\PaymentNetworkResource;
use App\Models\PaymentNetwork;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManagePaymentNetworks extends ManageRecords
{
    protected static string $resource = PaymentNetworkResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('新增充值网络')
                ->visible(fn (): bool => PaymentNetwork::query()->whereIn('code', PaymentNetwork::CODES)->count() < count(PaymentNetwork::CODES))
                ->using(fn (array $data): PaymentNetwork => PaymentNetwork::query()->forceCreate($data)),
        ];
    }
}
