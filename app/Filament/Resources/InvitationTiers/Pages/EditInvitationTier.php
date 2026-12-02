<?php

namespace App\Filament\Resources\InvitationTiers\Pages;

use App\Filament\Resources\InvitationTiers\InvitationTierResource;
use App\Services\Promotions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditInvitationTier extends EditRecord
{
    protected static string $resource = InvitationTierResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return app(Promotions::class)->saveInvitationTier($data, $record);
    }
}
