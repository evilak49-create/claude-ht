<?php

namespace App\Filament\Resources\AgentContests\Pages;

use App\Filament\Resources\AgentContests\AgentContestResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListAgentContests extends ListRecords
{
    protected static string $resource = AgentContestResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
