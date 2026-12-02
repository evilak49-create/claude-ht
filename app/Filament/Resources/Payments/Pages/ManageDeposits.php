<?php

namespace App\Filament\Resources\Payments\Pages;

use App\Filament\Resources\Payments\DepositResource;
use Filament\Resources\Pages\ManageRecords;

class ManageDeposits extends ManageRecords
{
    protected static string $resource = DepositResource::class;
}
