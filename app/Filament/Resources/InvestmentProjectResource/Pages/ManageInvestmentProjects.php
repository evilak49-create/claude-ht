<?php

namespace App\Filament\Resources\InvestmentProjectResource\Pages;

use App\Filament\Resources\InvestmentProjectResource;
use App\Models\InvestmentProject;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageInvestmentProjects extends ManageRecords
{
    protected static string $resource = InvestmentProjectResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->using(function (array $data): InvestmentProject {
                $record = InvestmentProject::query()->create($data);
                InvestmentProjectResource::publish($record);

                return $record;
            })->databaseTransaction(),
        ];
    }
}
