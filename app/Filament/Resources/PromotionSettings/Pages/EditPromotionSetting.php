<?php

namespace App\Filament\Resources\PromotionSettings\Pages;

use App\Filament\Resources\PromotionSettings\PromotionSettingResource;
use Filament\Resources\Pages\EditRecord;

class EditPromotionSetting extends EditRecord
{
    protected static string $resource = PromotionSettingResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return PromotionSettingResource::validateRanges($data);
    }
}
