<?php

namespace App\Filament\Resources\PromotionChannelResource\Pages;

use App\Filament\Resources\PromotionChannelResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManagePromotionChannels extends ManageRecords
{
    protected static string $resource = PromotionChannelResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('新增渠道')->mutateDataUsing(PromotionChannelResource::prepareTrackingData(...))];
    }
}
