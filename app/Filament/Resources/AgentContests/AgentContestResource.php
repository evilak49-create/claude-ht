<?php

namespace App\Filament\Resources\AgentContests;

use App\Filament\Resources\AgentContests\Pages\CreateAgentContest;
use App\Filament\Resources\AgentContests\Pages\EditAgentContest;
use App\Filament\Resources\AgentContests\Pages\ListAgentContests;
use App\Filament\Resources\AgentContests\Pages\ViewAgentContest;
use App\Filament\Resources\AgentContests\RelationManagers\RankingsRelationManager;
use App\Models\AgentContest;
use App\Services\AgentContests;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class AgentContestResource extends Resource
{
    protected static ?string $model = AgentContest::class;

    protected static string|UnitEnum|null $navigationGroup = '会员活动';

    protected static ?string $modelLabel = '代理争霸';

    protected static ?string $pluralModelLabel = '代理争霸';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('number')->label('期号')->required()->maxLength(40)->unique(ignoreRecord: true),
            TextInput::make('prize_cents')->label('奖金池（美分）')
                ->required()->integer()->minValue(1)->maxValue(999999999999999),
            DateTimePicker::make('starts_at')->label('开始时间（UTC）')->required(),
            DateTimePicker::make('ends_at')->label('结束时间（UTC）')->required(),
            DateTimePicker::make('next_starts_at')->label('下期开始和本期领奖截止（UTC）')->required(),
            TextInput::make('first_filler_phone')->label('第 1 名补位号码')->required()->maxLength(40),
            TextInput::make('second_filler_phone')->label('第 2 名补位号码')->required()->maxLength(40),
            TextInput::make('third_filler_phone')->label('第 3 名补位号码')->required()->maxLength(40),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('number')->label('期号')->searchable(),
            TextColumn::make('prize_cents')->label('奖金池')->money('USD', divideBy: 100),
            TextColumn::make('starts_at')->label('开始时间')->dateTime()->sortable(),
            TextColumn::make('ends_at')->label('结束时间')->dateTime(),
            TextColumn::make('next_starts_at')->label('下期开始')->dateTime(),
            TextColumn::make('settled_at')->label('定榜时间')->dateTime(),
        ])->defaultSort('starts_at', 'desc')->recordActions([
            ViewAction::make(),
            EditAction::make(),
            Action::make('settle')->label('确认最终排名')
                ->visible(fn (AgentContest $record): bool => $record->ends_at->isPast() && ! $record->settled_at)
                ->requiresConfirmation()
                ->action(function (AgentContest $record): void {
                    app(AgentContests::class)->settle($record->id);
                    Notification::make()->title('最终排名已确认')->success()->send();
                }),
        ]);
    }

    public static function canEdit(Model $record): bool
    {
        return $record->starts_at->isFuture() && parent::canEdit($record);
    }

    public static function getRelations(): array
    {
        return [RankingsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAgentContests::route('/'),
            'create' => CreateAgentContest::route('/create'),
            'view' => ViewAgentContest::route('/{record}'),
            'edit' => EditAgentContest::route('/{record}/edit'),
        ];
    }
}
