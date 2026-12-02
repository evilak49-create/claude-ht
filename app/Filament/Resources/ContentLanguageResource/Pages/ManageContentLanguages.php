<?php

namespace App\Filament\Resources\ContentLanguageResource\Pages;

use App\Filament\Resources\ContentLanguageResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageContentLanguages extends ManageRecords
{
    protected static string $resource = ContentLanguageResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->using(fn (array $data) => ContentLanguageResource::save($data, $this))];
    }
}
