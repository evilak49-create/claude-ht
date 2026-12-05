<?php

namespace App\Filament\Resources\InvitationTiers\Pages;

use App\Filament\Resources\InvitationTiers\InvitationTierResource;
use App\Services\Promotions;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateInvitationTier extends CreateRecord
{
    protected static string $resource = InvitationTierResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        return app(Promotions::class)->saveInvitationTier(['kind' => static::getResource()::KIND, ...$data]);
    }
}
