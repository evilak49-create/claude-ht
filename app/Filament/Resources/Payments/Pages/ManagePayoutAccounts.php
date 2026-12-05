<?php

namespace App\Filament\Resources\Payments\Pages;

use App\Filament\Resources\Payments\PayoutAccountResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManagePayoutAccounts extends ManageRecords
{
    protected static string $resource = PayoutAccountResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('新增出款地址')->using(fn (array $data) => PayoutAccountResource::save($data))];
    }
}
