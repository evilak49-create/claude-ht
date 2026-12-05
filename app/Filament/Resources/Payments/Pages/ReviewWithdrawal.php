<?php

namespace App\Filament\Resources\Payments\Pages;

use App\Filament\Forms\ProseEditor;
use App\Filament\Resources\Pages\RecordOperationForm;
use App\Filament\Resources\Payments\WithdrawalResource;
use App\Services\Payments;
use Filament\Facades\Filament;
use Livewire\Attributes\Locked;

class ReviewWithdrawal extends RecordOperationForm
{
    protected static string $resource = WithdrawalResource::class;

    #[Locked]
    public string $decision;

    public function mount(int|string $record, string $decision = ''): void
    {
        abort_unless(in_array($decision, ['cancel', 'reject'], true), 404);
        $this->decision = $decision;
        parent::mount($record);
    }

    public function getTitle(): string
    {
        return $this->decision === 'cancel' ? '取消提现并全额退回' : '拒绝提现并保留原扣款';
    }

    protected function canOperate(): bool
    {
        return Filament::auth()->user()?->allows('funds.payout') ?? false;
    }

    protected function fields(): array
    {
        return [ProseEditor::plain('reason', 255)->label($this->decision === 'cancel' ? '取消原因' : '拒绝原因')->required()];
    }

    protected function perform(array $data): void
    {
        $payments = app(Payments::class);
        if ($this->decision === 'cancel') {
            $payments->cancel($this->record->id, $data['reason'], Filament::auth()->id());
        } else {
            $payments->reject($this->record->id, $data['reason'], Filament::auth()->id());
        }
    }

    protected function successTitle(): string
    {
        return '审核结果已保存';
    }
}
