<?php

namespace App\Filament\Resources;

use App\Filament\AdminResource;
use App\Filament\Resources\PromotionChannelResource\Pages\ManagePromotionChannels;
use App\Models\PromotionChannel;
use App\Services\ChannelAttribution;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;

class PromotionChannelResource extends AdminResource
{
    private const TYPES = ['none' => '无', 'facebook' => 'Facebook', 'tiktok' => 'TikTok', 'gtm' => 'GTM'];

    private const TRACKING_FIELDS = [
        'facebook' => ['label' => 'Facebook Pixel ID', 'pattern' => '/\A[0-9]{5,40}\z/', 'hint' => '填写 5 至 40 位数字。'],
        'tiktok' => ['label' => 'TikTok Pixel Code', 'pattern' => '/\A[A-Z0-9]{5,50}\z/', 'hint' => '填写 5 至 50 位大写英文字母或数字。'],
        'gtm' => ['label' => 'GTM 网页容器 ID', 'pattern' => '/\AGTM-[A-Z0-9]{3,40}\z/', 'hint' => '填入以 GTM- 开头的网页容器 ID。'],
    ];

    protected static ?string $model = PromotionChannel::class;

    protected static ?string $pluralModelLabel = '渠道列表';

    protected static string|\UnitEnum|null $navigationGroup = '推广管理';

    public static function canAccess(): bool
    {
        return auth('admin')->user()?->allows('promotions.manage') ?? false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('渠道名称')->required()->maxLength(100),
            Select::make('promotion_domain_id')->label('投放域名')->relationship('domain', 'host', fn ($query) => $query->where('enabled', true))
                ->required()->searchable()->disabledOn('edit'),
            Select::make('tracking_type')->label('埋点')->options(self::TYPES)->default('none')->required()->live()
                ->afterStateUpdated(function (Set $set): void {
                    $set('tracking_id', null);
                    $set('tracking_token', null);
                    $set('tracking_test_code', null);
                }),
            TextInput::make('tracking_id')
                ->label(fn (Get $get) => self::TRACKING_FIELDS[$get('tracking_type')]['label'] ?? '埋点标识')
                ->regex(fn (Get $get) => self::TRACKING_FIELDS[$get('tracking_type')]['pattern'] ?? null)
                ->helperText(fn (Get $get) => self::TRACKING_FIELDS[$get('tracking_type')]['hint'] ?? null)
                ->visible(fn (Get $get) => isset(self::TRACKING_FIELDS[$get('tracking_type')]))
                ->required(fn (Get $get) => isset(self::TRACKING_FIELDS[$get('tracking_type')]))->maxLength(80),
            TextInput::make('tracking_token')
                ->label(fn (Get $get) => $get('tracking_type') === 'facebook' ? 'Conversions API 访问令牌' : 'Events API 访问令牌')
                ->visible(fn (Get $get) => self::usesTrackingToken($get('tracking_type')))
                ->required(fn (Get $get, ?PromotionChannel $record): bool => self::usesTrackingToken($get('tracking_type'))
                    && ! self::hasExistingTrackingToken($record, $get('tracking_type')))
                ->helperText(fn (Get $get, ?PromotionChannel $record): string => self::hasExistingTrackingToken($record, $get('tracking_type'))
                    ? '已保存令牌。留空继续使用，填写新值即可更换。'
                    : '从平台事件管理工具获取对应的服务端访问令牌。')
                ->password()->formatStateUsing(fn () => null)->maxLength(2048),
            TextInput::make('tracking_test_code')->label('测试事件代码')
                ->visible(fn (Get $get) => self::usesTrackingToken($get('tracking_type')))
                ->helperText('从平台测试事件页面复制。测试完成后清空并保存。')->maxLength(80),
            TextInput::make('note')->label('备注')->maxLength(255),
        ]);
    }

    public static function prepareTrackingData(array $data): array
    {
        if ($data['tracking_type'] === 'none') {
            $data['tracking_id'] = null;
        }
        if (! self::usesTrackingToken($data['tracking_type'])) {
            $data['tracking_token'] = null;
            $data['tracking_test_code'] = null;
        } elseif (blank($data['tracking_token'] ?? null)) {
            unset($data['tracking_token']);
        }

        return $data;
    }

    private static function usesTrackingToken(?string $provider): bool
    {
        return in_array($provider, ['facebook', 'tiktok'], true);
    }

    private static function hasExistingTrackingToken(?PromotionChannel $record, ?string $provider): bool
    {
        return $record?->tracking_type === $provider && filled($record?->tracking_token);
    }

    protected static ?string $recordDateColumn = null;

    public static function table(Table $table): Table
    {
        $metric = static function (string $key, string $label): TextColumn {
            return TextColumn::make($key)->label($label)->state(function (PromotionChannel $record, $livewire) use ($key) {
                $today = now('Asia/Singapore')->toDateString();
                $period = $livewire->getTableFilterState('period') ?? [];
                $report = app(ChannelAttribution::class)->report($record->id, ($period['from'] ?? null) ?: $today, ($period['until'] ?? null) ?: $today);

                return $key === 'spend' ? number_format($report[$key] / 100, 2).' USD' : $report[$key];
            });
        };

        return $table->columns([
            TextColumn::make('id')->label('ID'),
            TextColumn::make('name')->label('渠道名称')->searchable(),
            TextColumn::make('link')->label('投放链接')->state(fn (PromotionChannel $record) => $record->publicLink())->limit(31)
                ->tooltip(fn (PromotionChannel $record) => $record->publicLink())->copyable(),
            TextColumn::make('tracking_type')->label('埋点')->formatStateUsing(fn ($state) => self::TYPES[$state] ?? $state),
            $metric('visits', '访客'), $metric('cost_visits', '访客成本'),
            $metric('registrations', '注册'), $metric('cost_registrations', '注册成本'),
            $metric('rentals', '首次出租'), $metric('cost_rentals', '首次出租成本'), $metric('spend', '投放费用'),
            TextColumn::make('note')->label('备注')->toggleable(),
        ])->filters([
            SelectFilter::make('domain')->label('投放域名')->relationship('domain', 'host'),
            Filter::make('period')->label('报表日期（UTC+8）')->schema([
                DatePicker::make('from')->label('开始')->default(fn () => now('Asia/Singapore')->toDateString()),
                DatePicker::make('until')->label('结束')->default(fn () => now('Asia/Singapore')->toDateString())->afterOrEqual('from'),
            ])->query(fn ($query) => $query),
        ])->recordActions([
            EditAction::make()->mutateDataUsing(static::prepareTrackingData(...)),
            ActionGroup::make([
            Action::make('trackingEvents')->label('回传记录')
                ->authorize(fn (): bool => static::canAccess())
                ->modalHeading('最近 20 条回传记录')->modalSubmitAction(false)->modalCancelActionLabel('关闭')->modalWidth('5xl')
                ->modalContent(fn (PromotionChannel $record) => view('filament.promotion-tracking-events', [
                    'events' => DB::table('promotion_events')->where('promotion_channel_id', $record->id)->latest('id')->limit(20)
                        ->get(['provider', 'event', 'state', 'attempts', 'last_error', 'occurred_at', 'delivered_at']),
                ])),
            Action::make('cost')->label('录入投放费用')->schema([
                DatePicker::make('day')->label('费用归属日')->default(fn () => now('Asia/Singapore')->toDateString())->required(),
                TextInput::make('amount')->label('金额（USD）')->regex('/^\d{1,9}(?:\.\d{1,2})?$/D')->required(),
            ])->action(function (PromotionChannel $record, array $data): void {
                [$whole, $fraction] = array_pad(explode('.', (string) $data['amount']), 2, '');
                DB::table('promotion_costs')->upsert([[
                    'promotion_channel_id' => $record->id, 'day' => $data['day'],
                    'amount_cents' => 100 * (int) $whole + (int) str_pad($fraction, 2, '0'),
                    'created_at' => now(), 'updated_at' => now(),
                ]], ['promotion_channel_id', 'day'], ['amount_cents', 'updated_at']);
            }),
            ])->label('更多操作')->tooltip('更多操作'),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManagePromotionChannels::route('/')];
    }
}
