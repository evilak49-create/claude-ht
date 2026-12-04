<?php

namespace App\Filament\Resources\InvitationTiers;

use App\Filament\Resources\InvitationTiers\Pages\CreateInvitationTier;
use App\Filament\Resources\InvitationTiers\Pages\EditInvitationTier;
use App\Filament\Resources\InvitationTiers\Pages\ListInvitationTiers;
use App\Models\InvitationTier;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use UnitEnum;

class InvitationTierResource extends Resource
{
    protected static ?string $model = InvitationTier::class;

    protected static string|UnitEnum|null $navigationGroup = '会员活动';

    protected static ?string $modelLabel = '邀请任务档位';

    protected static ?string $pluralModelLabel = '邀请任务档位';

    private const TASK_LABELS = ['rental' => '邀请好友出租'];

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('kind', 'rental');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('kind')->label('任务')->options(self::TASK_LABELS)->required()->disabledOn('edit'),
            TextInput::make('position')->label('档位')->disabled()->visibleOn('edit'),
            TextInput::make('target')->label('达标人数')->required()->integer()->minValue(1)->maxValue(2147483647),
            TextInput::make('reward_cents')->label('奖励（美分）')
                ->required()->integer()->minValue(1)->maxValue(999999999999999),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('kind')->label('任务')->formatStateUsing(fn (string $state): string => self::TASK_LABELS[$state]),
            TextColumn::make('position')->label('档位')->sortable(),
            TextColumn::make('target')->label('达标人数'),
            TextColumn::make('reward_cents')->label('奖励')->money('USD', divideBy: 100),
        ])->filters([
            SelectFilter::make('kind')->label('任务')->options(self::TASK_LABELS),
        ])->defaultSort('position')->recordActions([EditAction::make()]);
    }

    public static function canEdit(Model $record): bool
    {
        return parent::canEdit($record) && ! DB::table('invitation_claims')->where('tier_id', $record->id)->exists();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInvitationTiers::route('/'),
            'create' => CreateInvitationTier::route('/create'),
            'edit' => EditInvitationTier::route('/{record}/edit'),
        ];
    }
}
