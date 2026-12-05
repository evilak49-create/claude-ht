<?php

namespace App\Filament\Resources\InvitationTiers;

use App\Filament\AdminResource;
use App\Filament\Resources\AgentContests\AgentContestResource;
use App\Filament\Resources\InvitationTiers\Pages\CreateInvitationTier;
use App\Filament\Resources\InvitationTiers\Pages\EditInvitationTier;
use App\Filament\Resources\InvitationTiers\Pages\ListInvitationTiers;
use App\Models\InvitationTier;
use App\Services\Promotions;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use UnitEnum;

class InvitationTierResource extends AdminResource
{
    protected static ?string $model = InvitationTier::class;

    protected static string|UnitEnum|null $navigationGroup = '活动管理';

    protected static ?string $modelLabel = '邀请出租';

    protected static ?string $pluralModelLabel = '邀请出租';

    protected static ?int $navigationSort = 30;

    public const KIND = 'rental';

    private const TASK_LABELS = ['rental' => '邀请好友出租', 'purchase' => '邀请好友购买'];

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('kind', static::KIND);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Placeholder::make('task')->label('任务')->content(self::TASK_LABELS[static::KIND]),
            TextInput::make('position')->label('档位')->disabled()->visibleOn('edit'),
            TextInput::make('target')->label('达标人数')->required()->integer()->minValue(1)->maxValue(2147483647),
            TextInput::make('reward_cents')->label('奖励')->prefix('USD')
                ->required()->numeric()->minValue(0.01)->maxValue(9999999999999.99)->rule('decimal:0,2')
                ->formatStateUsing(fn ($state): ?float => $state === null ? null : $state / 100)
                ->dehydrateStateUsing(fn ($state): int => (int) round((float) $state * 100)),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('id')->label('ID')->sortable(),
            TextColumn::make('position')->label('档位')->sortable(),
            TextColumn::make('target')->label('达标人数'),
            TextColumn::make('reward_cents')->label('奖励')->money('USD', divideBy: 100),
            TextColumn::make('completed_members')->label('完成人数')->numeric()
                ->state(fn (InvitationTier $record): int => app(Promotions::class)->completedInvitationTier($record)->count()),
            TextColumn::make('created_at')->label('创建时间')->dateTime(timezone: 'Asia/Singapore'),
        ])->defaultSort('position')->recordActions([
            Action::make('progress')->label('查看达标及领取')->modal()->modalSubmitAction(false)->schema([
                TextEntry::make('members')->label('会员、达标、领取')->listWithLineBreaks()->placeholder('暂无达标会员')
                    ->state(fn (InvitationTier $record): array => app(Promotions::class)->completedInvitationTier($record)
                        ->join('users', 'users.id', '=', 'progress.user_id')->orderBy('progress.user_id')
                        ->get(['users.phone', 'progress.*'])->map(fn ($member): string => ($member->phone ?: 'ID '.$member->user_id)
                            .' · '.($member->created_at ? '已领取 USD '.number_format($member->credited_cents / 100, 2)
                                .' · '.CarbonImmutable::parse($member->created_at, 'UTC')->setTimezone('Asia/Singapore')->toDateTimeString()
                                : '已达标，待领取'))->all()),
            ]),
            EditAction::make(),
        ]);
    }

    public static function canEdit(Model $record): bool
    {
        return AgentContestResource::canManage() && parent::canEdit($record)
            && ! DB::table('invitation_claims')->where('tier_id', $record->id)->exists();
    }

    public static function canCreate(): bool
    {
        return AgentContestResource::canManage() && parent::canCreate();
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
