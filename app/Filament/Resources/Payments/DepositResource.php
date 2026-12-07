<?php

namespace App\Filament\Resources\Payments;

use App\Filament\AdminResource;
use App\Filament\Resources\MemberResource;
use App\Filament\AdminStatus;
use App\Filament\Pages\DepositQuerySettings;
use App\Filament\Resources\Payments\Pages\ManageDeposits;
use App\Models\Deposit;
use App\Services\PaymentDispatch;
use App\Services\Payments;
use App\Services\BusinessCalendar;
use Filament\Notifications\Notification;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class DepositResource extends AdminResource
{
    protected static ?string $model = Deposit::class;

    protected static string|\UnitEnum|null $navigationGroup = '资金管理';

    protected static ?string $navigationLabel = '收款管理';

    protected static ?int $navigationSort = 10;

    protected static ?string $modelLabel = '收款';

    protected static ?string $pluralModelLabel = '收款列表';

    private const STATUSES = ['confirming' => '充值确认中', 'credited' => '已入账', 'below_precision' => '金额低于 1 美分'];

    private const SWEEP_STATUSES = ['queued' => '待归集', 'waiting_fee' => '待补手续费', 'sending' => '归集中', 'completed' => '已归集', 'failed' => '归集失败'];

    public static function getNavigationItemActiveRoutePattern(): array
    {
        return [
            ...(array) parent::getNavigationItemActiveRoutePattern(),
            ...(array) DepositAddressResource::getNavigationItemActiveRoutePattern(),
            ...(array) DepositMethodResource::getNavigationItemActiveRoutePattern(),
            ...(array) PaymentNetworkResource::getNavigationItemActiveRoutePattern(),
            ...(array) DepositQuerySettings::getNavigationItemActiveRoutePattern(),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('order_no')->label('订单编号')->searchable()->copyable(),
            TextColumn::make('user.name')->label('会员')->searchable()
                ->url(fn (Deposit $record): ?string => MemberResource::detailUrl($record->user)),
            TextColumn::make('user.phone')->label('手机号')->searchable()
                ->url(fn (Deposit $record): ?string => MemberResource::detailUrl($record->user)),
            TextColumn::make('method.token')->label('代币'),
            TextColumn::make('network')->label('网络'),
            TextColumn::make('amount')->label('链上金额'),
            TextColumn::make('amount_cents')->label('入账金额')->money('USD', divideBy: 100)
                ->getStateUsing(fn (Deposit $record) => $record->status === 'credited' ? $record->amount_cents : null),
            TextColumn::make('status')->label('充值状态')->badge()->formatStateUsing(fn (string $state) => self::STATUSES[$state] ?? $state)
                ->color(fn (string $state) => AdminStatus::color(self::STATUSES[$state] ?? $state)),
            TextColumn::make('confirmations')->label('确认数')->formatStateUsing(fn (int $state, Deposit $record) => "$state / {$record->required_confirmations}"),
            TextColumn::make('transaction_hash')->label('充值交易哈希')->limit(16)->copyable()->searchable(),
            TextColumn::make('transfer_index')->label('转账索引')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('depositAddress.address')->label('充值地址')->limit(16)->copyable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('sweep_status')->label('归集状态')->badge()->formatStateUsing(fn (string $state) => self::SWEEP_STATUSES[$state] ?? $state)
                ->color(fn (string $state) => AdminStatus::color(self::SWEEP_STATUSES[$state] ?? $state)),
            TextColumn::make('sweep_destination')->label('归集地址')->limit(16)->copyable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('sweep_transaction_hash')->label('归集交易哈希')->limit(16)->copyable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('created_at')->label('创建时间（UTC+8）')->dateTime('Y-m-d H:i:s', timezone: BusinessCalendar::TIMEZONE),
            TextColumn::make('credited_at')->label('入账时间')->dateTime(timezone: 'Asia/Singapore'),
        ])->filters([
            SelectFilter::make('status')->label('充值状态')->options(self::STATUSES),
            SelectFilter::make('sweep_status')->label('归集状态')->options(self::SWEEP_STATUSES),
            SelectFilter::make('network')->label('网络')->options(['BEP20' => 'BEP20', 'TRC20' => 'TRC20']),
            SelectFilter::make('batch')->label('归集批次')->options(fn () => \Illuminate\Support\Facades\DB::table('sweep_batches')->orderByDesc('id')->limit(100)->pluck('id', 'id'))
                ->query(fn ($query, array $data) => filled($data['value'] ?? null) ? $query->where('sweep_batch_id', $data['value']) : $query),
        ])->recordActions([
            Action::make('verify')->label('重新核对链上转账')->requiresConfirmation()
                ->authorize(fn () => auth('admin')->user()?->allows('funds.verify') ?? false)
                ->visible(fn (Deposit $record) => $record->status === 'confirming')
                ->action(function (Deposit $record, Payments $payments): void {
                    try {
                        $payments->checkDeposit('deposit-verify:'.$record->id.':'.intdiv(now()->timestamp, 60),
                            $record->depositAddress, $record->method, ['transaction_hash' => $record->transaction_hash]);
                    } catch (\RuntimeException $exception) {
                        report($exception);
                        Notification::make()->title('链上查询暂时不可用，请稍后重试')->danger()->send();

                        return;
                    }
                    Notification::make()->title('已提交链上核对')->success()->send();
                }),
            Action::make('retry_sweep')->label('重新归集')->requiresConfirmation()
                ->authorize(fn () => auth('admin')->user()?->allows('funds.sweep') ?? false)
                ->visible(fn (Deposit $record) => $record->sweep_status === 'failed')
                ->action(fn (Deposit $record) => app(PaymentDispatch::class)->retrySweep($record->id)),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageDeposits::route('/')];
    }
}
