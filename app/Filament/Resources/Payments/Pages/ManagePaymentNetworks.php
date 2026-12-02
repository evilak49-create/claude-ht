<?php

namespace App\Filament\Resources\Payments\Pages;

use App\Filament\Resources\Payments\PaymentNetworkResource;
use Filament\Resources\Pages\ManageRecords;

class ManagePaymentNetworks extends ManageRecords
{
    protected static string $resource = PaymentNetworkResource::class;
}
