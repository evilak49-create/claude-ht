<?php

namespace App\Filament\Resources\PromotionDomainResource\Pages;

use App\Filament\Resources\PromotionDomainResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManagePromotionDomains extends ManageRecords
{
    protected static string $resource = PromotionDomainResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('新增域名')];
    }
}
