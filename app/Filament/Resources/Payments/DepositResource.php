<?php

namespace App\Filament\Resources\Payments;

use App\Filament\Resources\Payments\Pages\ManageDeposits;
use App\Models\Deposit;
use App\Services\PaymentDispatch;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class DepositResource extends Resource
{
    protected static ?string $model = Deposit::class;

    protected static string|\UnitEnum|null $navigationGroup = '资金';

    protected static ?string $modelLabel = '充值与资金归集';

    private const STATUSES = ['confirming' => '充值确认中', 'credited' => '已入账', 'below_precision' => '金额低于 1 美分'];

    private const SWEEP_STATUSES = ['queued' => '待归集', 'sending' => '归集中', 'completed' => '已归集', 'failed' => '归集失败'];

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')->columns([
            TextColumn::make('order_no')->label('订单编号')->searchable()->copyable(),
            TextColumn::make('user.name')->label('会员')->searchable(),
            TextColumn::make('method.token')->label('代币'),
            TextColumn::make('network')->label('网络'),
            TextColumn::make('amount')->label('链上金额'),
            TextColumn::make('amount_cents')->label('入账金额')->money('USD', divideBy: 100)
                ->getStateUsing(fn (Deposit $record) => $record->status === 'credited' ? $record->amount_cents : null),
            TextColumn::make('status')->label('充值状态')->badge()->formatStateUsing(fn (string $state) => self::STATUSES[$state]),
            TextColumn::make('confirmations')->label('确认数')->formatStateUsing(fn (int $state, Deposit $record) => "$state / {$record->required_confirmations}"),
            TextColumn::make('transaction_hash')->label('充值交易哈希')->limit(16)->copyable()->searchable(),
            TextColumn::make('transfer_index')->label('转账索引')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('depositAddress.address')->label('充值地址')->limit(16)->copyable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('sweep_status')->label('归集状态')->badge()->formatStateUsing(fn (string $state) => self::SWEEP_STATUSES[$state]),
            TextColumn::make('sweep_destination')->label('归集地址')->limit(16)->copyable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('sweep_transaction_hash')->label('归集交易哈希')->limit(16)->copyable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('credited_at')->label('入账时间')->dateTime(),
        ])->filters([
            SelectFilter::make('status')->label('充值状态')->options(self::STATUSES),
            SelectFilter::make('sweep_status')->label('归集状态')->options(self::SWEEP_STATUSES),
        ])->recordActions([
            Action::make('retry_sweep')->label('重新归集')->requiresConfirmation()
                ->visible(fn (Deposit $record) => $record->sweep_status === 'failed')
                ->action(fn (Deposit $record) => app(PaymentDispatch::class)->retrySweep($record->id)),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageDeposits::route('/')];
    }
}
