<?php

namespace App\Filament\Resources\Payments;

use App\Filament\AdminResource;
use App\Filament\Resources\MemberResource;
use App\Filament\AdminStatus;
use App\Filament\Resources\Payments\Pages\ManageWithdrawals;
use App\Filament\Resources\Payments\Pages\ViewWithdrawal;
use App\Models\Withdrawal;
use App\Services\Payments;
use App\Services\BusinessCalendar;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use App\Filament\Resources\Payments\Pages\ReviewWithdrawal;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Select;
use App\Models\PayoutAccount;
use App\Models\Administrator;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class WithdrawalResource extends AdminResource
{
    protected static ?string $model = Withdrawal::class;

    protected static string|\UnitEnum|null $navigationGroup = '资金管理';

    protected static ?string $navigationLabel = '出款管理';

    protected static ?int $navigationSort = 20;

    protected static ?string $modelLabel = '提现审核';

    private const STATUSES = ['review' => '待审核', 'transfer' => '出款中', 'verify' => '出款待核对', 'completed' => '已到账', 'failed' => '出款失败', 'cancelled' => '已取消', 'rejected' => '已拒绝'];

    public static function statusLabel(string $status): string
    {
        return self::STATUSES[$status] ?? $status;
    }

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
        return $table->searchPlaceholder('搜索订单号、会员、地址或哈希')->columns([
            TextColumn::make('order_no')->label('订单号')->searchable()->copyable()->weight('semibold')->color('primary'),
            TextColumn::make('user.name')->label('会员')->searchable()->description(fn (Withdrawal $record) => $record->user?->phone)
                ->url(fn (Withdrawal $record): ?string => MemberResource::detailUrl($record->user)),
            TextColumn::make('user.phone')->label('手机号')->searchable()->toggleable(isToggledHiddenByDefault: true)
                ->url(fn (Withdrawal $record): ?string => MemberResource::detailUrl($record->user)),
            TextColumn::make('token')->label('币种／网络')->badge()->color('gray')->formatStateUsing(fn (string $state, Withdrawal $record) => $state.' · '.$record->network),
            TextColumn::make('address')->label('收款地址')->searchable()->copyable()->formatStateUsing(fn (string $state) => strlen($state) > 16 ? substr($state, 0, 7).'…'.substr($state, -6) : $state),
            TextColumn::make('amount_cents')->label('预计到账')->weight('semibold')->formatStateUsing(fn (int $state, Withdrawal $record) => number_format($state / 100, 2).' '.$record->token),
            TextColumn::make('fee_cents')->label('手续费')->money('USD', divideBy: 100),
            TextColumn::make('total_debit_cents')->label('申请金额')->money('USD', divideBy: 100),
            TextColumn::make('status')->label('状态')->badge()->formatStateUsing(fn (string $state) => self::statusLabel($state))
                ->color(fn (string $state) => AdminStatus::color(self::statusLabel($state))),
            TextColumn::make('transaction_hash')->label('交易哈希')->limit(16)->copyable()->searchable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('reviewer.name')->label('审核人')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('reviewed_at')->label('审核时间')->dateTime()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('failure_reason')->label('失败原因')->wrap()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('created_at')->label('创建时间（UTC+8）')->dateTime('Y-m-d H:i:s', timezone: BusinessCalendar::TIMEZONE),
        ])->filters([
            SelectFilter::make('status')->label('状态')->options(self::STATUSES),
            SelectFilter::make('token')->label('币种')->options(['USDT' => 'USDT', 'USDC' => 'USDC']),
            SelectFilter::make('network')->label('网络')->options(['BEP20' => 'BEP20', 'TRC20' => 'TRC20']),
        ])->recordActionsColumnLabel('操作')->recordActions([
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
                    TextInput::make('key_suffix')->label('密钥密码')->password()->required(),
                ])
                ->authorize(fn () => auth('admin')->user()?->allows('funds.payout') ?? false)
                ->visible(fn (Withdrawal $record) => $record->status === 'review')
                ->successNotificationTitle('通过成功')
                ->successRedirectUrl(fn (Withdrawal $record) => self::getUrl('view', ['record' => $record]))
                ->action(function (Withdrawal $record, #[\SensitiveParameter] array $data): void {
                    $user = auth('admin')->user();
                    abort_unless($user instanceof Administrator && $user->allows('funds.payout'), 403);
                    app(Payments::class)->approve($record->id, $user->id, (int) $data['payout_account_id'], $data['key_suffix']);
                }),
            Action::make('cancel')->label('取消并全额退回')
                ->authorize(fn () => auth('admin')->user()?->allows('funds.payout') ?? false)
                ->visible(fn (Withdrawal $record) => $record->status === 'review')
                ->url(fn (Withdrawal $record): string => self::getUrl('review', ['record' => $record, 'decision' => 'cancel'])),
            Action::make('reject')->label('拒绝并保留原扣款')->color('danger')
                ->authorize(fn () => auth('admin')->user()?->allows('funds.payout') ?? false)
                ->visible(fn (Withdrawal $record) => $record->status === 'review')
                ->url(fn (Withdrawal $record): string => self::getUrl('review', ['record' => $record, 'decision' => 'reject'])),
            ])->label('审核操作')->tooltip('审核操作'),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageWithdrawals::route('/'),
            'view' => ViewWithdrawal::route('/{record}/details'),
            'review' => ReviewWithdrawal::route('/{record}/review/{decision}'),
        ];
    }
}
