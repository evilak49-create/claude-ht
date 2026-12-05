<?php

namespace App\Filament\Resources\Payments\Pages;

use App\Filament\Resources\Payments\WithdrawalResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

class ViewWithdrawal extends ViewRecord
{
    protected static string $resource = WithdrawalResource::class;

    protected string $view = 'filament.payments.view-withdrawal';

    public function getTitle(): string
    {
        return '出款详情 · '.$this->getRecord()->order_no;
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')->label('返回出款管理')->color('gray')->url(WithdrawalResource::getUrl()),
        ];
    }
}
