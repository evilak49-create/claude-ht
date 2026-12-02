<?php

namespace App\Filament\Resources\AgentContests\Pages;

use App\Filament\Resources\AgentContests\AgentContestResource;
use App\Services\AgentContests;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateAgentContest extends CreateRecord
{
    protected static string $resource = AgentContestResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return app(AgentContests::class)->saveConfiguration($data);
    }
}
