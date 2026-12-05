<?php

namespace App\Filament\Resources\RentalApplicationResource\Pages;

use App\Filament\Forms\ProseEditor;
use App\Filament\Resources\Pages\RecordOperationForm;
use App\Filament\Resources\RentalApplicationResource;
use App\Services\RentalWorkflow;
use Filament\Facades\Filament;

class RejectRentalApplication extends RecordOperationForm
{
    protected static string $resource = RentalApplicationResource::class;

    protected static ?string $title = '拒绝出租申请';

    protected function canOperate(): bool
    {
        return Filament::auth()->user()?->allows('rentals.manage') ?? false;
    }

    protected function fields(): array
    {
        return [ProseEditor::plain('reason', 1000)->label('拒绝原因')->required()];
    }

    protected function perform(array $data): void
    {
        app(RentalWorkflow::class)->review($this->record->id, (int) Filament::auth()->id(), false, $data['reason']);
    }

    protected function successTitle(): string
    {
        return '审核结果已保存';
    }
}
