<?php

namespace App\Filament\Resources\Payments\Pages;

use App\Filament\Resources\Payments\PayoutAccountResource;
use App\Filament\Resources\Payments\WithdrawalSettingResource;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use App\Filament\Resources\Payments\WithdrawalResource;
use Filament\Resources\Pages\ManageRecords;

class ManageWithdrawals extends ManageRecords
{
    protected static string $resource = WithdrawalResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('payoutAccounts')->label('付款账户')->visible(fn (): bool => PayoutAccountResource::canAccess())
                ->url(fn (): string => PayoutAccountResource::getUrl())->button(),
            Action::make('withdrawalSettings')->label('出款配置')->icon(Heroicon::Cog6Tooth)
                ->visible(fn (): bool => WithdrawalSettingResource::canAccess())
                ->url(fn (): string => WithdrawalSettingResource::getUrl())->button(),
        ];
    }

    public function getExtraBodyAttributes(): array
    {
        return ['class' => 'ops-page ops-withdrawals'];
    }
}
