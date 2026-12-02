<?php

namespace App\Filament\Resources\Payments\Pages;

use App\Filament\Resources\Payments\WithdrawalSettingResource;
use Filament\Resources\Pages\ManageRecords;

class ManageWithdrawalSettings extends ManageRecords
{
    protected static string $resource = WithdrawalSettingResource::class;
}
