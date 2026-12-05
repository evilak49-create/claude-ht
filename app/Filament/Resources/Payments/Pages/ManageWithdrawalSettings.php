<?php

namespace App\Filament\Resources\Payments\Pages;

use App\Filament\Resources\Payments\WithdrawalSettingResource;
use Filament\Resources\Pages\ManageRecords;
use Filament\Actions\CreateAction;

class ManageWithdrawalSettings extends ManageRecords
{
    protected static string $resource = WithdrawalSettingResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('新增手续费规则')];
    }
}
