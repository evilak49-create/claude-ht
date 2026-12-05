<?php

namespace App\Filament\Resources;

use App\Filament\Resources\WalletEntryResource\Pages\ListWalletEntries;
use App\Models\WalletEntry;
use App\Services\WalletBusinessReference;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Filters\Filter;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class WalletEntryResource extends Resource
{
    protected static ?string $model = WalletEntry::class;

    protected static ?string $modelLabel = '资金流水';

    protected static ?string $pluralModelLabel = '资金明细';

    protected static string|\UnitEnum|null $navigationGroup = '资金管理';

    protected static ?string $navigationLabel = '资金明细';

    protected static ?int $navigationSort = 30;

    private const TYPES = [
        'deposit' => '充值',
        'withdrawal' => '提现',
        'withdrawal_refund' => '提现退款',
        'rental' => '出租租金',
        'shop_purchase' => '商城购买',
        'shop_pickup' => '账号提货费',
        'investment_purchase' => '历史业务支出',
        'investment' => '历史业务入账',
        'commission' => '团队返佣',
        'activity_reward' => '活动奖励',
        'manual_adjustment' => '人工调账',
    ];

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('id')->label('流水编号')->searchable(),
            TextColumn::make('user.phone')->label('会员手机')->searchable(),
            TextColumn::make('type')->label('类型')->badge()->formatStateUsing(fn (string $state) => self::TYPES[$state] ?? $state),
            TextColumn::make('reference')->label('关联订单')->searchable()
                ->state(fn (WalletEntry $record) => app(WalletBusinessReference::class)->resolve($record)['label'])
                ->url(fn (WalletEntry $record) => app(WalletBusinessReference::class)->resolve($record)['url']),
            TextColumn::make('amount_cents')->label('变动金额')->money('USD', divideBy: 100)
                ->color(fn (int $state) => $state > 0 ? 'success' : 'danger'),
            TextColumn::make('balance_before')->label('变动前余额')->state(fn (WalletEntry $record) => $record->balance_after_cents - $record->amount_cents)->money('USD', divideBy: 100),
            TextColumn::make('balance_after_cents')->label('变动后余额')->money('USD', divideBy: 100),
            TextColumn::make('metadata.administrator_name')->label('操作人')->placeholder('—')->toggleable(),
            TextColumn::make('metadata.reason')->label('调账原因')->limit(40)
                ->tooltip(fn (?string $state): ?string => $state)->placeholder('—')->toggleable(),
            TextColumn::make('created_at')->label('入账时间')->dateTime(timezone: 'Asia/Singapore')->sortable(),
        ])->defaultSort('id', 'desc')->filters([
            SelectFilter::make('type')->label('类型')->options(self::TYPES),
            SelectFilter::make('member')->label('会员')->relationship('user', 'phone')->searchable(),
            Filter::make('period')->label('入账时间')->schema([DatePicker::make('from')->label('从'), DatePicker::make('until')->label('到')])
                ->query(fn ($query, array $data) => $query
                    ->when($data['from'] ?? null, fn ($q, $date) => $q->where('created_at', '>=', \App\Services\BusinessCalendar::dayStart($date)))
                    ->when($data['until'] ?? null, fn ($q, $date) => $q->where('created_at', '<', \App\Services\BusinessCalendar::dayStart($date)->addDay()))),
            SelectFilter::make('direction')->label('收支')->options(['in' => '收入', 'out' => '支出'])
                ->query(fn ($query, array $data) => match ($data['value'] ?? null) {
                    'in' => $query->where('amount_cents', '>', 0),
                    'out' => $query->where('amount_cents', '<', 0),
                    default => $query,
                }),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListWalletEntries::route('/')];
    }
}
