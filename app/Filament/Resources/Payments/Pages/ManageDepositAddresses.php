<?php

namespace App\Filament\Resources\Payments\Pages;

use App\Filament\Resources\Payments\DepositAddressResource;
use Filament\Resources\Pages\ManageRecords;

class ManageDepositAddresses extends ManageRecords
{
    protected static string $resource = DepositAddressResource::class;
}
