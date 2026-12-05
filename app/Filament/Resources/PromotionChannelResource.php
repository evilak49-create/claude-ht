<?php

namespace App\Filament\Resources;

use App\Filament\Resources\PromotionChannelResource\Pages\ManagePromotionChannels;
use App\Models\PromotionChannel;
use App\Services\ChannelAttribution;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;

class PromotionChannelResource extends Resource
{
    private const TYPES = ['none' => '无', 'facebook' => 'Facebook', 'tiktok' => 'TikTok', 'gtm' => 'GTM'];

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
            Select::make('tracking_type')->label('埋点')->options(self::TYPES)->default('none')->required()->live(),
            TextInput::make('tracking_id')->label('埋点标识')->visible(fn (Get $get) => $get('tracking_type') !== 'none')
                ->required(fn (Get $get) => $get('tracking_type') !== 'none')->maxLength(80),
            TextInput::make('note')->label('备注')->maxLength(255),
        ]);
    }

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
            TextColumn::make('link')->label('投放链接')->state(fn (PromotionChannel $record) => $record->publicLink())->copyable(),
            TextColumn::make('tracking_type')->label('埋点')->formatStateUsing(fn ($state) => self::TYPES[$state] ?? $state),
            $metric('visits', '访客'), $metric('cost_visits', '访客成本'),
            $metric('registrations', '注册'), $metric('cost_registrations', '注册成本'),
            $metric('rentals', '首次出租'), $metric('cost_rentals', '首次出租成本'), $metric('spend', '投放费用'),
            TextColumn::make('note')->label('备注')->toggleable(),
        ])->filters([
            SelectFilter::make('domain')->label('投放域名')->relationship('domain', 'host'),
            Filter::make('period')->label('报表日期')->schema([
                DatePicker::make('from')->label('开始')->default(fn () => now('Asia/Singapore')->toDateString()),
                DatePicker::make('until')->label('结束')->default(fn () => now('Asia/Singapore')->toDateString())->afterOrEqual('from'),
            ])->query(fn ($query) => $query),
        ])->recordActions([
            EditAction::make(),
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
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManagePromotionChannels::route('/')];
    }
}
