<?php

namespace App\Filament\Resources\AgentContests\Pages;

use App\Filament\Resources\AgentContests\AgentContestResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewAgentContest extends ViewRecord
{
    protected static string $resource = AgentContestResource::class;

    protected function getHeaderActions(): array
    {
        return [EditAction::make()];
    }
}
