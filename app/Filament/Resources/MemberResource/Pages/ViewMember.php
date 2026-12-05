<?php

namespace App\Filament\Resources\MemberResource\Pages;

use App\Filament\Resources\MemberResource;
use App\Filament\Resources\WalletEntryResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

class ViewMember extends ViewRecord
{
    protected static string $resource = MemberResource::class;

    protected function getHeaderActions(): array
    {
        $member = $this->getRecord();

        return [
            Action::make('wallet')->label('资金流水')
                ->authorize(fn () => auth('admin')->user()?->allows('funds.view') ?? false)
                ->url(fn () => WalletEntryResource::getUrl('index', ['tableFilters' => ['member' => ['value' => $member->id]]])),
            MemberResource::memberActions($member),
        ];
    }
}
