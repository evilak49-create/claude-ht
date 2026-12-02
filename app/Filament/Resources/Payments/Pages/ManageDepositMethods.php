<?php

namespace App\Filament\Resources\Payments\Pages;

use App\Filament\Resources\Payments\DepositMethodResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageDepositMethods extends ManageRecords
{
    protected static string $resource = DepositMethodResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
