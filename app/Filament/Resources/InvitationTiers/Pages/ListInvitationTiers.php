<?php

namespace App\Filament\Resources\InvitationTiers\Pages;

use App\Filament\Resources\InvitationTiers\InvitationTierResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListInvitationTiers extends ListRecords
{
    protected static string $resource = InvitationTierResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
