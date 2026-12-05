<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SupportConversationResource\Pages\ListSupportConversations;
use App\Models\Administrator;
use App\Models\ContentLanguage;
use App\Models\SupportConversation;
use App\Models\SupportExchange;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class SupportConversationResource extends Resource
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

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('id')->label('会话 ID')->searchable()->sortable(),
            TextColumn::make('visitor_type')->label('身份')->badge()
                ->state(fn (SupportConversation $record): string => $record->member ? '会员' : '游客'),
            TextColumn::make('identity')->label('会员号 / 匿名号')->wrap()
                ->state(fn (SupportConversation $record): string => $record->member
                    ? '#'.$record->user_id.' · '.($record->member->phone ?? '—') : $record->guest_id)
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
                ->formatStateUsing(fn (string $state): string => SupportExchange::STATES[$state] ?? $state),
        ])->defaultSort('last_message_at', 'desc')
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
                Filter::make('message_time')->label('最近消息时间')->schema([
                    DatePicker::make('from')->label('起始日'),
                    DatePicker::make('until')->label('结束日'),
                ])->query(fn (Builder $query, array $data): Builder => $query->whereHas('latestExchange',
                    fn (Builder $exchange) => $exchange
                        ->when($data['from'] ?? null, fn (Builder $q, string $date) => $q->where('updated_at', '>=',
                            CarbonImmutable::parse($date, 'Asia/Singapore')->startOfDay()->setTimezone(config('app.timezone'))))
                        ->when($data['until'] ?? null, fn (Builder $q, string $date) => $q->where('updated_at', '<',
                            CarbonImmutable::parse($date, 'Asia/Singapore')->addDay()->startOfDay()->setTimezone(config('app.timezone')))))),
            ])->recordActions([
                Action::make('details')->label('查看')->modal()->authorize(fn (): bool => self::canAccess())
                    ->modalHeading(fn (SupportConversation $record): string => '会话 #'.$record->id)
                    ->modalSubmitAction(false)->modalCancelActionLabel('关闭')
                    ->modalContent(fn (SupportConversation $record) => view('filament.support-conversation', [
                        'conversation' => $record,
                        'events' => $record->exchanges()->orderBy('id')->get()->flatMap(function (SupportExchange $exchange): array {
                            $events = [[
                                'name' => '访客', 'text' => $exchange->question, 'date' => $exchange->created_at, 'exchange' => null,
                            ]];
                            if ($exchange->answer !== null && $exchange->answered_at !== null) {
                                $events[] = [
                                    'name' => $exchange->handoff_reason ? '系统 · 转人工' : 'AI',
                                    'text' => $exchange->answer, 'date' => $exchange->answered_at, 'exchange' => $exchange,
                                ];
                            }

                            return $events;
                        })->sortBy('date'),
                        'memberUrl' => $record->member && MemberResource::canAccess()
                            ? MemberResource::getUrl('index', ['tableSearch' => $record->member->phone ?? $record->user_id]) : null,
                    ])),
            ]);
    }

    private static function filterLatest(Builder $query, string $column, ?string $value): Builder
    {
        return $query->when($value, fn (Builder $query) =>
            $query->whereHas('latestExchange', fn (Builder $exchange) => $exchange->where($column, $value)));
    }

    public static function getPages(): array
    {
        return ['index' => ListSupportConversations::route('/')];
    }
}
