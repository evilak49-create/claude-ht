<?php

namespace App\Filament\Resources\RentalProjectResource\Pages;

use App\Filament\Resources\RentalProjectResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ManageRentalProjects extends ListRecords
{
    protected static string $resource = RentalProjectResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->authorize(fn (): bool => RentalProjectResource::canManage())];
    }
}
