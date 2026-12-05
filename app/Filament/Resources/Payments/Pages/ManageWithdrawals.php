<?php

namespace App\Filament\Resources\Payments\Pages;

use App\Filament\Resources\Payments\PayoutAccountResource;
use App\Filament\Resources\Payments\WithdrawalSettingResource;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Support\Icons\Heroicon;
use App\Filament\Resources\Payments\WithdrawalResource;
use Filament\Resources\Pages\ManageRecords;

class ManageWithdrawals extends ManageRecords
{
    protected static string $resource = WithdrawalResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([
                Action::make('payoutAccounts')->label('付款地址')->visible(fn (): bool => PayoutAccountResource::canAccess())
                    ->url(fn (): string => PayoutAccountResource::getUrl()),
                Action::make('withdrawalSettings')->label('最低金额与手续费')->visible(fn (): bool => WithdrawalSettingResource::canAccess())
                    ->url(fn (): string => WithdrawalSettingResource::getUrl()),
            ])->label('出款配置')->icon(Heroicon::Cog6Tooth)->button(),
        ];
    }

    public function getExtraBodyAttributes(): array
    {
        return ['class' => 'ops-page ops-withdrawals'];
    }
}
