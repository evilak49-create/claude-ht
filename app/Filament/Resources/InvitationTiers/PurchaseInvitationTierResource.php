<?php

namespace App\Filament\Resources\InvitationTiers;

use App\Filament\Resources\InvitationTiers\Pages\CreatePurchaseInvitationTier;
use App\Filament\Resources\InvitationTiers\Pages\EditPurchaseInvitationTier;
use App\Filament\Resources\InvitationTiers\Pages\ListPurchaseInvitationTiers;

class PurchaseInvitationTierResource extends InvitationTierResource
{
    protected static ?string $slug = 'purchase-invitation-tiers';

    protected static ?string $modelLabel = '邀请购买';

    protected static ?string $pluralModelLabel = '邀请购买';

    protected static ?int $navigationSort = 40;

    public const KIND = 'purchase';

    public static function getPages(): array
    {
        return [
            'index' => ListPurchaseInvitationTiers::route('/'),
            'create' => CreatePurchaseInvitationTier::route('/create'),
            'edit' => EditPurchaseInvitationTier::route('/{record}/edit'),
        ];
    }
}
