<?php

namespace App\Filament\Resources\Payments;

use App\Filament\Resources\Payments\Pages\ManageWithdrawals;
use App\Models\Withdrawal;
use App\Services\Payments;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Select;
use App\Models\PayoutAccount;
use App\Models\Administrator;
use Illuminate\Validation\ValidationException;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class WithdrawalResource extends Resource
{
    protected static ?string $model = Withdrawal::class;

    protected static string|\UnitEnum|null $navigationGroup = '资金管理';

    protected static ?string $modelLabel = '提现审核';

    private const STATUSES = ['review' => '待审核', 'transfer' => '出款中', 'verify' => '出款待核对', 'completed' => '已到账', 'failed' => '出款失败', 'cancelled' => '已取消', 'rejected' => '已拒绝'];

    public static function table(Table $table): Table
    {
        return $table->defaultSort('created_at')->columns([
            TextColumn::make('order_no')->label('订单编号')->searchable()->copyable(),
            TextColumn::make('user.name')->label('会员')->searchable(),
            TextColumn::make('user.phone')->label('手机号')->searchable(),
            TextColumn::make('token')->label('币种'),
            TextColumn::make('network')->label('网络'),
            TextColumn::make('address')->label('订单收款地址')->searchable()->copyable(),
            TextColumn::make('amount_cents')->label('预计到账')->formatStateUsing(fn (int $state) => number_format($state / 100, 2)),
            TextColumn::make('fee_cents')->label('手续费')->money('USD', divideBy: 100),
            TextColumn::make('total_debit_cents')->label('申请金额')->money('USD', divideBy: 100),
            TextColumn::make('status')->label('状态')->badge()->formatStateUsing(fn (string $state) => self::STATUSES[$state]),
            TextColumn::make('transaction_hash')->label('交易哈希')->limit(16)->copyable()->searchable(),
            TextColumn::make('reviewer.name')->label('审核人')->toggleable(),
            TextColumn::make('reviewed_at')->label('审核时间')->dateTime()->toggleable(),
            TextColumn::make('failure_reason')->label('失败原因')->wrap()->toggleable(),
            TextColumn::make('created_at')->label('申请时间')->dateTime(),
        ])->filters([
            SelectFilter::make('status')->label('状态')->options(self::STATUSES)->default('review'),
            SelectFilter::make('token')->label('币种')->options(['USDT' => 'USDT', 'USDC' => 'USDC']),
            SelectFilter::make('network')->label('网络')->options(['BEP20' => 'BEP20', 'TRC20' => 'TRC20']),
        ])->recordActions([
            Action::make('approve')->label('通过并安排转账')
                ->modalDescription(fn (Withdrawal $record) => $record->network.' '.$record->address.' · '.number_format($record->amount_cents / 100, 2).' '.$record->token)
                ->schema([
                    Select::make('payout_account_id')->label('付款地址')->required()
                        ->options(fn (Withdrawal $record) => PayoutAccount::query()->where('token', $record->token)->where('network', $record->network)->where('enabled', true)->pluck('address', 'id'))
                        ->default(fn (Withdrawal $record) => PayoutAccount::query()->where('token', $record->token)->where('network', $record->network)->where('enabled', true)->where('is_default', true)->value('id')),
                    TextInput::make('totp')->label('验证器验证码')->required()->rule('digits:6'),
                ])
                ->authorize(fn () => auth('admin')->user()?->allows('funds.payout') ?? false)
                ->visible(fn (Withdrawal $record) => $record->status === 'review')
                ->action(function (Withdrawal $record, array $data): void {
                    $user = auth('admin')->user();
                    abort_unless($user instanceof Administrator && $user->allows('funds.payout'), 403);
                    if (! $user->consumeTotp((string) $data['totp'])) {
                        throw ValidationException::withMessages(['mountedActions.0.data.totp' => '验证码无效或已使用。']);
                    }
                    app(Payments::class)->approve($record->id, $user->id, (int) $data['payout_account_id']);
                }),
            Action::make('cancel')->label('取消并全额退回')
                ->authorize(fn () => auth('admin')->user()?->allows('funds.payout') ?? false)
                ->visible(fn (Withdrawal $record) => $record->status === 'review')
                ->schema([Textarea::make('reason')->label('取消原因')->required()->maxLength(255)])
                ->action(fn (Withdrawal $record, array $data) => app(Payments::class)->cancel($record->id, $data['reason'], auth('admin')->id())),
            Action::make('reject')->label('拒绝并保留原扣款')->color('danger')
                ->authorize(fn () => auth('admin')->user()?->allows('funds.payout') ?? false)
                ->visible(fn (Withdrawal $record) => $record->status === 'review')
                ->schema([Textarea::make('reason')->label('拒绝原因')->required()->maxLength(255)])
                ->action(fn (Withdrawal $record, array $data) => app(Payments::class)->reject($record->id, $data['reason'], auth('admin')->id())),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageWithdrawals::route('/')];
    }
}
