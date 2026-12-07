<?php

namespace App\Filament\Resources\InvitationTiers;

use App\Filament\AdminResource;
use App\Filament\Resources\AgentContests\AgentContestResource;
use App\Filament\Resources\InvitationTiers\Pages\CreateInvitationTier;
use App\Filament\Resources\InvitationTiers\Pages\EditInvitationTier;
use App\Filament\Resources\InvitationTiers\Pages\ListInvitationTiers;
use App\Models\InvitationTier;
use App\Models\User;
use App\Services\Promotions;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\TextInput;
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
        ])->recordActions([
            Action::make('progress')->label('查看达标及领取')->modalHeading('达标及领取名单')
                ->modalWidth('3xl')->modalSubmitAction(false)->modalCancelActionLabel('关闭')->stickyModalFooter()
                ->modalContent(fn (InvitationTier $record) => view('filament.invitation-tier-progress', [
                    'tier' => $record,
                    'task' => self::TASK_LABELS[static::KIND],
                    'members' => User::query()->joinSub(app(Promotions::class)->completedInvitationTier($record),
                        'tier_progress', 'users.id', '=', 'tier_progress.user_id')->orderBy('users.id')
                        ->get(['users.id', 'users.phone', 'users.name', 'tier_progress.created_at as claimed_at', 'tier_progress.credited_cents']),
                ])),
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
