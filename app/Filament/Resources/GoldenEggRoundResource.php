<?php

namespace App\Filament\Resources;

use App\Filament\AdminResource;
use App\Filament\AdminStatus;
use App\Filament\Resources\GoldenEggRoundResource\Pages\ListGoldenEggRounds;
use App\Models\GoldenEggRound;
use App\Services\BusinessCalendar;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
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
            TextColumn::make('user.phone')->label('会员')->searchable(),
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
        ])->defaultSort('id', 'desc')->recordActions([
            Action::make('invitees')->label('好友名单')->modal()->modalSubmitAction(false)->schema([
                TextEntry::make('invited_members')->label('好友及注册时间')->listWithLineBreaks()->placeholder('暂无记录')
                    ->state(fn (GoldenEggRound $record): array => $record->invitees()->orderByPivot('created_at')->get()
                        ->map(fn ($friend) => ($friend->phone ?: 'ID '.$friend->id).' · '.self::date($friend->pivot->created_at))->all()),
            ]),
            Action::make('smashes')->label('砸蛋记录')->modal()->modalSubmitAction(false)->schema([
                TextEntry::make('round_smashes')->label('砸蛋时间、奖励、累计、入账')->listWithLineBreaks()->placeholder('暂无记录')
                    ->state(fn (GoldenEggRound $record): array => DB::table('golden_egg_smashes')->where('round_id', $record->id)->oldest('id')->get()
                        ->map(fn ($smash): string => self::date($smash->created_at)
                            .' · 奖励 '.self::usd($smash->awarded_cents).' · 累计 '.self::usd($smash->progress_cents)
                            .' · 入账 '.self::usd($smash->credited_cents))->all()),
                TextEntry::make('wallet_entry')->label('奖励流水 ID')->placeholder('—')
                    ->state(fn (GoldenEggRound $record) => DB::table('wallet_entries')->where('user_id', $record->user_id)
                        ->where('type', 'activity_reward')->where('reference', "golden-egg:$record->id")->value('id')),
            ]),
        ]);
    }

    private static function date(string $value): string
    {
        return CarbonImmutable::parse($value, 'UTC')->setTimezone(BusinessCalendar::TIMEZONE)->toDateTimeString();
    }

    private static function usd(int $cents): string
    {
        return 'USD '.number_format($cents / 100, 2);
    }

    public static function getPages(): array
    {
        return ['index' => ListGoldenEggRounds::route('/')];
    }
}
