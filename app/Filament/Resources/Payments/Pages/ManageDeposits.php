<?php

namespace App\Filament\Resources\Payments\Pages;

use App\Filament\Pages\DepositQuerySettings;
use App\Filament\Resources\Payments\DepositAddressResource;
use App\Filament\Resources\Payments\DepositMethodResource;
use App\Filament\Resources\Payments\DepositResource;
use App\Filament\Resources\Payments\PaymentNetworkResource;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;

class ManageDeposits extends ManageRecords
{
    protected static string $resource = DepositResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('memberAddresses')->label('会员充值地址')->color('gray')
                ->visible(fn (): bool => DepositAddressResource::canAccess())
                ->url(fn (): string => DepositAddressResource::getUrl()),
            ActionGroup::make([
                Action::make('depositMethods')->label('币种与合约')->visible(fn (): bool => DepositMethodResource::canAccess())
                    ->url(fn (): string => DepositMethodResource::getUrl()),
                Action::make('depositNetworks')->label('充值网络')->visible(fn (): bool => PaymentNetworkResource::canAccess())
                    ->url(fn (): string => PaymentNetworkResource::getUrl()),
                Action::make('depositQuery')->label('查链设置')->visible(fn (): bool => DepositQuerySettings::canAccess())
                    ->url(fn (): string => DepositQuerySettings::getUrl()),
            ])->label('收款配置')->icon(Heroicon::Cog6Tooth)->button(),
        ];
    }
}
