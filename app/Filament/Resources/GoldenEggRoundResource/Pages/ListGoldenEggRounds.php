<?php

namespace App\Filament\Resources\GoldenEggRoundResource\Pages;

use App\Filament\Resources\GoldenEggRoundResource;
use App\Filament\Resources\PromotionSettings\PromotionSettingResource;
use App\Models\PromotionSetting;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

class ListGoldenEggRounds extends ListRecords
{
    protected static string $resource = GoldenEggRoundResource::class;

    protected static ?string $title = '砸金蛋';

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make('configure')
                ->label('配置')
                ->icon(Heroicon::Cog6Tooth)
                ->modalHeading('砸金蛋配置')
                ->record(fn (): PromotionSetting => PromotionSetting::current())
                ->authorize(fn (PromotionSetting $record): bool => PromotionSettingResource::canEdit($record))
                ->schema(fn (Schema $schema): Schema => PromotionSettingResource::form($schema)),
        ];
    }
}
