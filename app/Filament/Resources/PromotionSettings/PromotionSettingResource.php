<?php

namespace App\Filament\Resources\PromotionSettings;

use App\Filament\Resources\PromotionSettings\Pages\EditPromotionSetting;
use App\Filament\Resources\PromotionSettings\Pages\ListPromotionSettings;
use App\Models\PromotionSetting;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class PromotionSettingResource extends Resource
{
    protected static ?string $model = PromotionSetting::class;

    protected static string|UnitEnum|null $navigationGroup = '会员活动';

    protected static ?string $modelLabel = '金蛋与返佣设置';

    protected static ?string $pluralModelLabel = '金蛋与返佣设置';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('egg_target_cents')->label('每轮金蛋目标（美分）')
                ->required()->integer()->minValue(100)->maxValue(999999999999999)
                ->helperText('修改后从下一轮开始生效。'),
            self::rate('egg_first_bps', '首次砸蛋比例', 9000, 9500),
            self::rate('level_one_bps', '一级返佣比例'),
            self::rate('level_two_bps', '二级返佣比例'),
            self::rate('level_three_bps', '三级返佣比例'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('egg_target_cents')->label('每轮金蛋目标')->money('USD', divideBy: 100),
            self::rateColumn('egg_first_bps', '首次砸蛋比例'),
            self::rateColumn('level_one_bps', '一级返佣比例'),
            self::rateColumn('level_two_bps', '二级返佣比例'),
            self::rateColumn('level_three_bps', '三级返佣比例'),
        ])->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPromotionSettings::route('/'),
            'edit' => EditPromotionSetting::route('/{record}/edit'),
        ];
    }

    private static function rate(string $field, string $label, int $min = 0, int $max = 10000): TextInput
    {
        return TextInput::make($field)->label($label)->required()->integer()->minValue($min)->maxValue($max)
            ->suffix('基点')->helperText('100 基点 = 1%');
    }

    private static function rateColumn(string $field, string $label): TextColumn
    {
        return TextColumn::make($field)->label($label)->formatStateUsing(fn ($state): string => number_format($state / 100, 2).'%');
    }
}
