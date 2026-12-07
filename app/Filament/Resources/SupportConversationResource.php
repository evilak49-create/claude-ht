<?php

namespace App\Filament\Resources;

use App\Filament\AdminDateFilter;
use App\Filament\AdminResource;
use App\Filament\AdminStatus;
use App\Filament\Resources\SupportConversationResource\Pages\ListSupportConversations;
use App\Filament\Resources\SupportConversationResource\Pages\ViewSupportConversation;
use App\Models\Administrator;
use App\Models\ContentLanguage;
use App\Models\SupportConversation;
use App\Models\SupportExchange;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class SupportConversationResource extends AdminResource
{
    protected static ?string $model = SupportConversation::class;

    protected static string|UnitEnum|null $navigationGroup = '客服管理';

    protected static ?string $modelLabel = '会话';

    protected static ?string $pluralModelLabel = '会话记录';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof Administrator && $user->allows('support.view');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereHas('exchanges')
            ->with(['member', 'firstExchange', 'latestExchange'])
            ->addSelect(['last_message_at' => SupportExchange::query()
                ->select('updated_at')->whereColumn('support_conversation_id', 'support_conversations.id')
                ->latest('updated_at')->latest('id')->limit(1)]);
    }

    protected static ?string $recordDateColumn = null;

    protected static string $recordSortColumn = 'last_message_at';

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('id')->label('会话 ID')->searchable()->sortable(),
            TextColumn::make('visitor_type')->label('身份')->badge()
                ->state(fn (SupportConversation $record): string => $record->member ? '会员' : '游客'),
            TextColumn::make('identity')->label('会员号 / 匿名号')->wrap()
                ->state(fn (SupportConversation $record): string => $record->member
                    ? '#'.$record->user_id.' · '.($record->member->phone ?: $record->member->name) : $record->guest_id)
                ->url(fn (SupportConversation $record): ?string => MemberResource::detailUrl($record->member))
                ->searchable(query: fn (Builder $query, string $search) => $query
                    ->where('guest_id', 'like', '%'.$search.'%')
                    ->orWhereHas('member', fn (Builder $member) => $member->where('phone', 'like', '%'.$search.'%')
                        ->when(ctype_digit($search), fn (Builder $member) => $member->orWhereKey((int) $search)))),
            TextColumn::make('firstExchange.question')->label('开场问题')->wrap()->limit(70)
                ->searchable(query: fn (Builder $query, string $search) => $query->whereHas('exchanges',
                    fn (Builder $exchange) => $exchange->where('question', 'like', '%'.$search.'%')
                        ->orWhere('answer', 'like', '%'.$search.'%'))),
            TextColumn::make('last_message')->label('最近摘要')->wrap()->limit(90)
                ->state(fn (SupportConversation $record): ?string => $record->latestExchange?->answer ?? $record->latestExchange?->question),
            TextColumn::make('last_message_at')->label('最近消息时间')->dateTime(timezone: 'Asia/Singapore')->sortable(),
            TextColumn::make('latestExchange.language')->label('语言'),
            TextColumn::make('latestExchange.state')->label('AI 状态')->badge()
                ->formatStateUsing(fn (string $state): string => SupportExchange::STATES[$state] ?? $state)
                ->color(fn (string $state) => AdminStatus::color(SupportExchange::STATES[$state] ?? $state)),
        ])
            ->filters([
                SelectFilter::make('visitor')->label('访客身份')->options(['member' => '会员', 'guest' => '游客'])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'member' => $query->whereNotNull('user_id'),
                        'guest' => $query->whereNull('user_id'),
                        default => $query,
                    }),
                SelectFilter::make('language')->label('语言')->options(fn () => ContentLanguage::pluck('label', 'code'))
                    ->query(fn (Builder $query, array $data) => self::filterLatest($query, 'language', $data['value'] ?? null)),
                SelectFilter::make('state')->label('AI 状态')->options(SupportExchange::STATES)
                    ->query(fn (Builder $query, array $data) => self::filterLatest($query, 'state', $data['value'] ?? null)),
                AdminDateFilter::make('message_time', '最近消息日期')
                    ->query(fn (Builder $query, array $data): Builder => filled($data['from'] ?? null) || filled($data['until'] ?? null)
                        ? $query->whereHas('latestExchange', fn (Builder $exchange) => AdminDateFilter::apply($exchange, 'updated_at', $data))
                        : $query),
            ])->recordActions([
                Action::make('details')->label('查看')->authorize(fn (): bool => self::canAccess())
                    ->url(fn (SupportConversation $record): string => self::getUrl('view', ['record' => $record])),
            ]);
    }

    private static function filterLatest(Builder $query, string $column, ?string $value): Builder
    {
        return $query->when($value, fn (Builder $query) => $query->whereHas('latestExchange', fn (Builder $exchange) => $exchange->where($column, $value)));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSupportConversations::route('/'),
            'view' => ViewSupportConversation::route('/{record}'),
        ];
    }
}
