<?php

namespace App\Filament\Resources\AgentContests\Pages;

use App\Filament\Resources\AgentContests\AgentContestResource;
use App\Services\AgentContests;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditAgentContest extends EditRecord
{
    protected static string $resource = AgentContestResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return app(AgentContests::class)->saveConfiguration($data, $record);
    }
}
