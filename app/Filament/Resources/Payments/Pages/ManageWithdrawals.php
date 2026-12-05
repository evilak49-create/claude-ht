<?php

namespace App\Filament\Resources\Payments\Pages;

use App\Filament\Resources\Payments\WithdrawalResource;
use Filament\Resources\Pages\ManageRecords;

class ManageWithdrawals extends ManageRecords
{
    protected static string $resource = WithdrawalResource::class;

    public function getExtraBodyAttributes(): array
    {
        return ['class' => 'ops-page ops-withdrawals'];
    }
}
