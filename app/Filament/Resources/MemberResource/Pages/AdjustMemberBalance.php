<?php

namespace App\Filament\Resources\MemberResource\Pages;

use App\Filament\Forms\ProseEditor;
use App\Filament\Resources\MemberResource;
use App\Filament\Resources\Pages\RecordOperationForm;
use App\Services\BusinessRule;
use App\Services\Wallet;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdjustMemberBalance extends RecordOperationForm
{
    protected static string $resource = MemberResource::class;

    protected static ?string $title = '调整会员余额';

    protected function canOperate(): bool
    {
        return Filament::auth()->user()?->allows('funds.adjust') ?? false;
    }

    public function getSubheading(): string
    {
        return '会员 #'.$this->record->id.' · 当前余额 '.number_format($this->record->balance_cents / 100, 2).' USD';
    }

    protected function fields(): array
    {
        return [
            Hidden::make('operation_id')->default(fn (): string => (string) Str::uuid())->required()->rule('uuid'),
            Select::make('direction')->label('调整方向')->options(['credit' => '加款', 'debit' => '扣款'])->required(),
            TextInput::make('amount')->label('金额')->suffix('USD')->numeric()->step(0.01)->minValue(0.01)
                ->regex('/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/D')->required(),
            ProseEditor::plain('reason', 500)->label('调整原因')->required(),
        ];
    }

    protected function perform(array $data): void
    {
        $administrator = Filament::auth()->user();
        [$whole, $fraction] = array_pad(explode('.', (string) $data['amount'], 2), 2, '');
        $cents = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');
        $reference = 'member-adjustment:'.$administrator->id.':'.$data['operation_id'];
        $metadata = [
            'administrator_id' => $administrator->id,
            'administrator_name' => $administrator->name,
            'reason' => $data['reason'],
        ];
        $wallet = app(Wallet::class);

        try {
            if ($data['direction'] === 'credit') {
                $wallet->credit($this->record->id, $cents, 'manual_adjustment', $reference, $metadata);
            } else {
                $wallet->debit($this->record->id, $cents, 'manual_adjustment', $reference, $metadata);
            }
        } catch (BusinessRule $exception) {
            throw ValidationException::withMessages(['data.amount' => $exception->getMessage()]);
        }
    }

    protected function successTitle(): string
    {
        return '余额调整已入账';
    }

    public function returnUrl(): string
    {
        return MemberResource::getUrl('view', ['record' => $this->record]);
    }
}
