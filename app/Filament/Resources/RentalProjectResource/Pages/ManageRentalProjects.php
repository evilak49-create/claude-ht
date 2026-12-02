<?php

namespace App\Filament\Resources\RentalProjectResource\Pages;

use App\Filament\Resources\RentalProjectResource;
use App\Models\RentalProject;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageRentalProjects extends ManageRecords
{
    protected static string $resource = RentalProjectResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->using(function (array $data): RentalProject {
                $record = RentalProject::query()->create($data);
                RentalProjectResource::publish($record);

                return $record;
            })->databaseTransaction(),
        ];
    }
}
