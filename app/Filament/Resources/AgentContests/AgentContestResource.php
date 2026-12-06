<?php

namespace App\Filament\Resources\AgentContests;

use App\Filament\AdminResource;
use App\Filament\AdminStatus;
use App\Filament\Resources\AgentContests\Pages\CreateAgentContest;
use App\Filament\Resources\AgentContests\Pages\EditAgentContest;
use App\Filament\Resources\AgentContests\Pages\ListAgentContests;
use App\Filament\Resources\AgentContests\Pages\ViewAgentContest;
use App\Filament\Resources\AgentContests\RelationManagers\RankingsRelationManager;
use App\Filament\Resources\AgentContests\RelationManagers\VirtualEntriesRelationManager;
use App\Models\Administrator;
use App\Models\AgentContest;
use App\Services\AgentContests;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Infolists\Components\TextEntry;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class AgentContestResource extends AdminResource
{
    protected static ?string $model = AgentContest::class;

    protected static string|UnitEnum|null $navigationGroup = '活动管理';

    protected static ?int $navigationSort = 10;

    protected static ?string $modelLabel = '代理争霸';

    protected static ?string $pluralModelLabel = '代理争霸';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('number')->label('期号')->required()->integer()->minValue(1)->maxValue(999999999)->unique(ignoreRecord: true),
            TextInput::make('prize_cents')->label('奖金池')->prefix('USD')
                ->required()->numeric()->minValue(0.01)->maxValue(9999999999999.99)->rule('decimal:0,2')->live(onBlur: true)
                ->formatStateUsing(fn ($state): ?float => $state === null ? null : $state / 100)
                ->dehydrateStateUsing(fn ($state): int => (int) round((float) $state * 100)),
            DateTimePicker::make('starts_at')->label('开始时间（UTC+8）')->timezone('Asia/Singapore')->required(),
            DateTimePicker::make('ends_at')->label('结束时间（UTC+8）')->timezone('Asia/Singapore')->required(),
            self::share('first_prize_bps', '第 1 名比例', 5000),
            self::share('second_prize_bps', '第 2 名比例', 3000),
            self::share('third_prize_bps', '第 3 名比例', 2000),
            TextEntry::make('prize_preview')->label('奖金预览')->state(function (Get $get): string {
                $shares = collect(['first_prize_bps', 'second_prize_bps', 'third_prize_bps'])
                    ->map(fn (string $field): int => (int) round((float) $get($field) * 100))->all();
                $total = (int) round((float) $get('prize_cents') * 100);
                if ($total <= 0 || array_sum($shares) !== 10000) {
                    return '请输入奖金池及合计为 100% 的分配比例。';
                }

                return collect(AgentContest::allocatePrizes($total, array_combine([1, 2, 3], $shares)))
                    ->map(fn (int $cents, int $rank): string => '第 '.$rank.' 名 USD '.number_format($cents / 100, 2))
                    ->implode(' · ');
            })->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('id')->label('ID')->sortable(),
            TextColumn::make('number')->label('期号')->searchable(),
            TextColumn::make('prize_cents')->label('奖金池')->money('USD', divideBy: 100),
            TextColumn::make('starts_at')->label('开始时间')->dateTime(timezone: 'Asia/Singapore')->sortable(),
            TextColumn::make('ends_at')->label('结束时间')->dateTime(timezone: 'Asia/Singapore'),
            TextColumn::make('participant_count')->label('参与人数')
                ->state(fn (AgentContest $record): int => app(AgentContests::class)->participantCount($record)),
            TextColumn::make('status')->label('状态')->badge()->state(fn (AgentContest $record): string => match (true) {
                $record->starts_at->isFuture() => '未开始',
                $record->ends_at->isFuture() => '进行中',
                $record->settled_at !== null => '已结束 · 已定榜',
                default => '已结束 · 待定榜',
            })
                ->color(AdminStatus::color(...)),
        ])->defaultSort('starts_at', 'desc')->recordActions([
            ViewAction::make(),
            EditAction::make(),
            Action::make('settle')->label('确认最终排名')
                ->authorize(fn (): bool => self::canManage())
                ->visible(fn (AgentContest $record): bool => $record->ends_at->isPast() && ! $record->settled_at)
                ->requiresConfirmation()
                ->action(function (AgentContest $record): void {
                    app(AgentContests::class)->settle($record->id);
                    Notification::make()->title('最终排名已确认')->success()->send();
                }),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('number')->label('期号'),
            TextEntry::make('prize_cents')->label('奖金池')->money('USD', divideBy: 100),
            TextEntry::make('starts_at')->label('开始时间')->dateTime(timezone: 'Asia/Singapore'),
            TextEntry::make('ends_at')->label('结束时间')->dateTime(timezone: 'Asia/Singapore'),
            TextEntry::make('claim_deadline')->label('领取截止')->dateTime(timezone: 'Asia/Singapore')
                ->state(fn (AgentContest $record) => $record->claimDeadline())->placeholder('下期未排定'),
            TextEntry::make('settled_at')->label('定榜时间')->dateTime(timezone: 'Asia/Singapore')->placeholder('待定榜'),
            TextEntry::make('live_rankings')->label('当前榜单')->listWithLineBreaks()->columnSpanFull()
                ->visible(fn (AgentContest $record): bool => $record->settled_at === null && $record->starts_at->lte(now()))
                ->state(fn (AgentContest $record): array => collect(app(AgentContests::class)->displayRankings($record))
                    ->map(fn (array $row): string => $row['rank'].' · '.$row['phone'].' · '.$row['activated_count'].' 人 · USD '
                        .number_format($row['prize_cents'] / 100, 2))->all())->placeholder('暂无上榜账号'),
        ]);
    }

    public static function canEdit(Model $record): bool
    {
        return self::canManage() && $record->starts_at->isFuture() && parent::canEdit($record);
    }

    public static function canCreate(): bool
    {
        return self::canManage() && parent::canCreate();
    }

    public static function canManage(): bool
    {
        $administrator = Filament::auth()->user();

        return $administrator instanceof Administrator && $administrator->allows('promotions.manage');
    }

    private static function share(string $field, string $label, int $default): TextInput
    {
        return TextInput::make($field)->label($label)->suffix('%')->required()->default($default)
            ->numeric()->minValue(0)->maxValue(100)->rule('decimal:0,2')->live(onBlur: true)
            ->formatStateUsing(fn ($state): ?float => $state === null ? null : $state / 100)
            ->dehydrateStateUsing(fn ($state): int => (int) round((float) $state * 100));
    }

    public static function getRelations(): array
    {
        return [RankingsRelationManager::class, VirtualEntriesRelationManager::class];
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
