<?php

namespace App\Filament\Resources\Payments;

use App\Filament\Resources\Payments\Pages\ManageWithdrawals;
use App\Models\Withdrawal;
use App\Services\Payments;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Select;
use App\Models\PayoutAccount;
use App\Models\Administrator;
use Illuminate\Validation\ValidationException;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class WithdrawalResource extends Resource
{
    protected static ?string $model = Withdrawal::class;

    protected static string|\UnitEnum|null $navigationGroup = '资金管理';

    protected static ?string $navigationLabel = '出款管理';

    protected static ?int $navigationSort = 20;

    protected static ?string $modelLabel = '提现审核';

    private const STATUSES = ['review' => '待审核', 'transfer' => '出款中', 'verify' => '出款待核对', 'completed' => '已到账', 'failed' => '出款失败', 'cancelled' => '已取消', 'rejected' => '已拒绝'];

    public static function getNavigationItemActiveRoutePattern(): array
    {
        return [
            ...(array) parent::getNavigationItemActiveRoutePattern(),
            ...(array) PayoutAccountResource::getNavigationItemActiveRoutePattern(),
            ...(array) WithdrawalSettingResource::getNavigationItemActiveRoutePattern(),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('created_at')->searchPlaceholder('搜索订单号、会员、地址或哈希')->columns([
            TextColumn::make('order_no')->label('订单号')->searchable()->copyable()->weight('semibold')->color('primary')->action('summary'),
            TextColumn::make('user.name')->label('会员')->searchable()->description(fn (Withdrawal $record) => $record->user?->phone),
            TextColumn::make('user.phone')->label('手机号')->searchable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('token')->label('币种／网络')->badge()->color('gray')->formatStateUsing(fn (string $state, Withdrawal $record) => $state.' · '.$record->network),
            TextColumn::make('address')->label('收款地址')->searchable()->copyable()->formatStateUsing(fn (string $state) => strlen($state) > 16 ? substr($state, 0, 7).'…'.substr($state, -6) : $state),
            TextColumn::make('amount_cents')->label('预计到账')->weight('semibold')->formatStateUsing(fn (int $state, Withdrawal $record) => number_format($state / 100, 2).' '.$record->token),
            TextColumn::make('fee_cents')->label('手续费')->money('USD', divideBy: 100),
            TextColumn::make('total_debit_cents')->label('申请金额')->money('USD', divideBy: 100),
            TextColumn::make('status')->label('状态')->badge()->formatStateUsing(fn (string $state) => self::STATUSES[$state])
                ->color(fn (string $state) => match ($state) {
                    'review', 'verify' => 'warning', 'transfer' => 'info', 'completed' => 'success', 'failed', 'rejected' => 'danger', default => 'gray',
                }),
            TextColumn::make('transaction_hash')->label('交易哈希')->limit(16)->copyable()->searchable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('reviewer.name')->label('审核人')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('reviewed_at')->label('审核时间')->dateTime()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('failure_reason')->label('失败原因')->wrap()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('created_at')->label('申请时间')->dateTime('m-d H:i', timezone: 'Asia/Singapore')
                ->tooltip(fn (Withdrawal $record) => $record->created_at?->timezone('Asia/Singapore')->format('Y-m-d H:i:s').' UTC+8'),
        ])->filters([
            SelectFilter::make('status')->label('状态')->options(self::STATUSES)->default('review'),
            SelectFilter::make('token')->label('币种')->options(['USDT' => 'USDT', 'USDC' => 'USDC']),
            SelectFilter::make('network')->label('网络')->options(['BEP20' => 'BEP20', 'TRC20' => 'TRC20']),
        ], layout: FiltersLayout::AboveContent)->recordActionsColumnLabel('操作')->recordActions([
            Action::make('summary')->label('查看')->button()->color('gray')
                ->modalHeading(fn (Withdrawal $record) => '出款详情 · '.$record->order_no)
                ->modalContent(fn (Withdrawal $record) => view('filament.payments.withdrawal-summary', ['record' => $record]))
                ->modalSubmitAction(false)->modalCancelActionLabel('关闭'),
            ActionGroup::make([
            Action::make('approve')->label('通过并安排转账')
                ->modalContent(fn (Withdrawal $record) => view('filament.payments.withdrawal-summary', ['record' => $record]))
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
            ])->label('审核操作')->tooltip('审核操作'),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageWithdrawals::route('/')];
    }
}
