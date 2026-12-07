<?php

namespace App\Filament\Resources;

use App\Filament\AdminResource;
use App\Filament\AdminStatus;
use App\Filament\Resources\GoldenEggRoundResource\Pages\ListGoldenEggRounds;
use App\Models\GoldenEggRound;
use App\Services\BusinessCalendar;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class GoldenEggRoundResource extends AdminResource
{
    protected static ?string $model = GoldenEggRound::class;

    protected static string|\UnitEnum|null $navigationGroup = '活动管理';

    protected static ?string $modelLabel = '砸金蛋轮次';

    protected static ?string $pluralModelLabel = '砸金蛋轮次';

    protected static ?string $navigationLabel = '砸金蛋';

    protected static ?int $navigationSort = 20;

    public static function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn (Builder $query) => $query->withCount('invitees')->addSelect([
            'first_smash_cents' => DB::table('golden_egg_smashes')->whereColumn('round_id', 'golden_egg_rounds.id')
                ->oldest('id')->limit(1)->select('awarded_cents'),
        ]))->columns([
            TextColumn::make('number')->label('轮次')->sortable(),
            TextColumn::make('user.phone')->label('会员')->searchable(['phone', 'name'])
                ->state(fn (GoldenEggRound $record): ?string => $record->user?->phone ?: $record->user?->name)
                ->url(fn (GoldenEggRound $record): ?string => MemberResource::detailUrl($record->user)),
            TextColumn::make('target_cents')->label('目标')->money('USD', divideBy: 100),
            TextColumn::make('first_smash_cents')->label('首砸金额')->money('USD', divideBy: 100)->placeholder('—'),
            TextColumn::make('progress_cents')->label('累计金额')->money('USD', divideBy: 100),
            TextColumn::make('invitees_count')->label('已邀人数')->numeric()->color('primary')
                ->action(fn (ListGoldenEggRounds $livewire, GoldenEggRound $record) => $livewire->mountAction(
                    'invitees', context: ['table' => true, 'recordKey' => (string) $record->getKey()],
                )),
            TextColumn::make('chances')->label('剩余机会')->numeric(),
            TextColumn::make('round_status')->label('状态')->badge()
                ->state(fn (GoldenEggRound $record): string => $record->completed_at ? '已入账' : '进行中')
                ->color(AdminStatus::color(...)),
            TextColumn::make('completed_at')->label('入账时间')->dateTime(timezone: BusinessCalendar::TIMEZONE),
        ])->recordActions([
            Action::make('invitees')->label('好友名单')->modalWidth('2xl')->modalSubmitAction(false)
                ->modalCancelActionLabel('关闭')->stickyModalFooter()
                ->modalContent(fn (GoldenEggRound $record) => view('filament.golden-egg.round-records', [
                    'round' => $record,
                    'isInviteList' => true,
                    'records' => $record->invitees()->orderByPivotDesc('created_at')->orderByPivotDesc('id')->get(),
                ])),
            Action::make('smashes')->label('砸蛋记录')->modalWidth('3xl')->modalSubmitAction(false)
                ->modalCancelActionLabel('关闭')->stickyModalFooter()
                ->modalContent(fn (GoldenEggRound $record) => view('filament.golden-egg.round-records', [
                    'round' => $record,
                    'isInviteList' => false,
                    'records' => DB::table('golden_egg_smashes')->where('round_id', $record->id)->latest()->latest('id')->get(),
                    'walletEntryId' => DB::table('wallet_entries')->where('user_id', $record->user_id)
                        ->where('type', 'activity_reward')->where('reference', "golden-egg:$record->id")->value('id'),
                ])),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListGoldenEggRounds::route('/')];
    }
}
