<?php

namespace App\Filament\Resources\Payments;

use App\Filament\Resources\Payments\Pages\ManageWithdrawals;
use App\Models\Withdrawal;
use App\Services\Payments;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class WithdrawalResource extends Resource
{
    protected static ?string $model = Withdrawal::class;

    protected static string|\UnitEnum|null $navigationGroup = '资金';

    protected static ?string $modelLabel = '提现审核';

    private const STATUSES = ['review' => '待审核', 'transfer' => '转账中', 'completed' => '已到账', 'failed' => '失败'];

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')->columns([
            TextColumn::make('order_no')->label('订单编号')->searchable()->copyable(),
            TextColumn::make('user.name')->label('会员')->searchable(),
            TextColumn::make('address')->label('BEP20 收款地址')->copyable(),
            TextColumn::make('amount_cents')->label('到账金额（USDT）')->formatStateUsing(fn (int $state) => number_format($state / 100, 2)),
            TextColumn::make('fee_cents')->label('手续费')->money('USD', divideBy: 100),
            TextColumn::make('total_debit_cents')->label('总扣款')->money('USD', divideBy: 100),
            TextColumn::make('status')->label('状态')->badge()->formatStateUsing(fn (string $state) => self::STATUSES[$state]),
            TextColumn::make('transaction_hash')->label('交易哈希')->limit(16)->copyable()->searchable(),
            TextColumn::make('reviewer.name')->label('审核人')->toggleable(),
            TextColumn::make('reviewed_at')->label('审核时间')->dateTime()->toggleable(),
            TextColumn::make('failure_reason')->label('失败原因')->wrap()->toggleable(),
            TextColumn::make('created_at')->label('申请时间')->dateTime(),
        ])->filters([
            SelectFilter::make('status')->label('状态')->options(self::STATUSES),
        ])->recordActions([
            Action::make('approve')->label('通过并安排转账')->requiresConfirmation()
                ->visible(fn (Withdrawal $record) => $record->status === 'review')
                ->action(fn (Withdrawal $record) => app(Payments::class)->approve($record->id, auth('admin')->id())),
            Action::make('reject')->label('拒绝并退回全额')->color('danger')
                ->visible(fn (Withdrawal $record) => $record->status === 'review')
                ->schema([Textarea::make('reason')->label('失败原因')->required()->maxLength(255)])
                ->action(fn (Withdrawal $record, array $data) => app(Payments::class)->reject($record->id, $data['reason'], auth('admin')->id())),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageWithdrawals::route('/')];
    }
}
