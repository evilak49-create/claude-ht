<?php

namespace App\Filament\Resources\MemberResource\Pages;

use App\Filament\Resources\MemberResource;
use App\Filament\Resources\WalletEntryResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

class ViewMember extends ViewRecord
{
    protected static string $resource = MemberResource::class;

    public function getExtraBodyAttributes(): array
    {
        return ['class' => 'ops-page ops-member-detail'];
    }

    public function getTitle(): string
    {
        return $this->getRecord()->name ?: '会员详情';
    }

    public function getSubheading(): ?string
    {
        $member = $this->getRecord();

        return '会员 #'.$member->id.' · '.($member->disabled_at ? '禁用' : '正常');
    }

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
