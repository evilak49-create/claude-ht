<?php

namespace App\Filament\Resources\PromotionSettings;

use App\Filament\Resources\AgentContests\AgentContestResource;
use App\Filament\Resources\PromotionSettings\Pages\EditPromotionSetting;
use App\Filament\Resources\PromotionSettings\Pages\ListPromotionSettings;
use App\Models\PromotionSetting;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class PromotionSettingResource extends Resource
{
    protected static ?string $model = PromotionSetting::class;

    protected static string|UnitEnum|null $navigationGroup = '活动管理';

    protected static ?string $modelLabel = '砸金蛋设置';

    protected static ?string $pluralModelLabel = '砸金蛋设置';

    protected static ?int $navigationSort = 25;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('egg_target_cents')->label('每轮金蛋目标')->prefix('USD')
                ->required()->numeric()->minValue(1)->maxValue(9999999999999.99)->rule('decimal:0,2')
                ->formatStateUsing(fn ($state): float => $state / 100)
                ->dehydrateStateUsing(fn ($state): int => (int) round((float) $state * 100))
                ->helperText('修改后从下一轮开始生效。'),
            self::rate('egg_first_bps', '首次比例下限'),
            self::rate('egg_first_max_bps', '首次比例上限'),
            self::rate('egg_later_min_bps', '后续比例下限'),
            self::rate('egg_later_max_bps', '后续比例上限'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('egg_target_cents')->label('每轮金蛋目标')->money('USD', divideBy: 100),
            self::rateColumn('egg_first_bps', '首次比例下限'),
            self::rateColumn('egg_first_max_bps', '首次比例上限'),
            self::rateColumn('egg_later_min_bps', '后续比例下限'),
            self::rateColumn('egg_later_max_bps', '后续比例上限'),
        ])->recordActions([EditAction::make()]);
    }

    public static function canEdit(Model $record): bool
    {
        return AgentContestResource::canManage() && parent::canEdit($record);
    }

    public static function validateRanges(array $data): array
    {
        foreach (['egg_first_max_bps' => 'egg_first_bps', 'egg_later_max_bps' => 'egg_later_min_bps'] as $maximum => $minimum) {
            if ($data[$maximum] < $data[$minimum]) {
                throw ValidationException::withMessages(['data.'.$maximum => '上限不能低于下限。']);
            }
        }

        return $data;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPromotionSettings::route('/'),
            'edit' => EditPromotionSetting::route('/{record}/edit'),
        ];
    }

    private static function rate(string $field, string $label): TextInput
    {
        return TextInput::make($field)->label($label)->suffix('%')->required()->numeric()->minValue(0.01)->maxValue(100)->rule('decimal:0,2')
            ->formatStateUsing(fn ($state): float => $state / 100)
            ->dehydrateStateUsing(fn ($state): int => (int) round((float) $state * 100));
    }

    private static function rateColumn(string $field, string $label): TextColumn
    {
        return TextColumn::make($field)->label($label)->formatStateUsing(fn ($state): string => number_format($state / 100, 2).'%');
    }
}
