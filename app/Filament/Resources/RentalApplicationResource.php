<?php

namespace App\Filament\Resources;

use App\Filament\Resources\RentalApplicationResource\Pages\ListRentalApplications;
use App\Models\Administrator;
use App\Models\RentalApplication;
use App\Services\BusinessRule;
use App\Services\BusinessCalendar;
use App\Services\RentalWorkflow;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\DatePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class RentalApplicationResource extends Resource
{
    protected static ?string $model = RentalApplication::class;

    protected static ?string $modelLabel = '出租审核';

    protected static ?string $pluralModelLabel = '出租申请';

    protected static string|\UnitEnum|null $navigationGroup = '出租管理';

    protected static ?int $navigationSort = 20;

    public static function table(Table $table): Table
    {
        return $table->modifyQueryUsing(fn (Builder $query) => $query->with(['user', 'shopItem']))->columns([
            TextColumn::make('order_no')->label('订单编号')->searchable()->copyable(),
            TextColumn::make('user.phone')->label('会员手机')->searchable(),
            TextColumn::make('project_name')->label('项目')->searchable(),
            TextColumn::make('contacts')->label('联系方式')->state(fn (RentalApplication $record): array => [
                $record->user?->email, $record->user?->telegram, $record->user?->whatsapp,
            ])->formatStateUsing(fn ($state) => $state ?: '—')->listWithLineBreaks(),
            TextColumn::make('source')->label('来源')->state(fn (RentalApplication $record): string => $record->shopItem ? '商城托管' : '自带账号'),
            TextColumn::make('status')->label('状态')->badge()->formatStateUsing(fn (string $state) => RentalApplication::STATUSES[$state]),
            TextColumn::make('daily_cents')->label('每日租金')->money('USD', divideBy: 100),
            TextColumn::make('paid_days')->label('发放进度')->formatStateUsing(fn (int $state, RentalApplication $record) => "$state / $record->days"),
            TextColumn::make('review_reason')->label('拒绝原因')->limit(35)->toggleable(),
            TextColumn::make('created_at')->label('提交时间')->dateTime(timezone: 'Asia/Singapore')->sortable(),
        ])->defaultSort('created_at', 'asc')->filters([
            SelectFilter::make('status')->label('状态')->options(RentalApplication::STATUSES)->default('pending'),
            SelectFilter::make('source')->label('来源')->options(['self' => '自带账号', 'shop' => '商城托管'])
                ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                    'self' => $query->doesntHave('shopItem'),
                    'shop' => $query->has('shopItem'),
                    default => $query,
                }),
            Filter::make('submit_date')->label('提交日期')->schema([
                DatePicker::make('from')->label('开始日期'),
                DatePicker::make('until')->label('结束日期')->afterOrEqual('from'),
            ])->query(fn (Builder $query, array $data): Builder => $query
                ->when($data['from'] ?? null, fn (Builder $orders, string $date) => $orders->where('created_at', '>=', BusinessCalendar::dayStart($date)))
                ->when($data['until'] ?? null, fn (Builder $orders, string $date) => $orders->where('created_at', '<', BusinessCalendar::dayStart($date)->addDay()))),
        ])->recordActions([
            Action::make('details')->label('查看详情')
                ->schema([
                    TextEntry::make('order_no')->label('订单编号')->copyable(),
                    TextEntry::make('project_name')->label('项目'),
                    TextEntry::make('created_at')->label('提交时间')->dateTime(timezone: 'Asia/Singapore'),
                    TextEntry::make('approved_at')->label('首次出租时间')->dateTime(timezone: 'Asia/Singapore'),
                    TextEntry::make('review_reason')->label('拒绝原因')->placeholder('—'),
                    TextEntry::make('cancelled_at')->label('取消时间')->dateTime(timezone: 'Asia/Singapore'),
                    TextEntry::make('received_cents')->label('已发放')->money('USD', divideBy: 100),
                    TextEntry::make('account_details')->label('账号资料')
                        ->visible(fn (): bool => self::canOperate())
                        ->state(fn (RentalApplication $record): array => self::accountFields($record))
                        ->listWithLineBreaks()->placeholder('无申请字段'),
                    TextEntry::make('terms_version')->label('条款版本'),
                ])->modal()->modalSubmitAction(false)->extraModalFooterActions([
                    Action::make('revealPassword')->label('显示密码')->color('gray')
                        ->authorize(fn (): bool => self::canOperate())
                        ->visible(fn (RentalApplication $record): bool => collect($record->application_fields)->contains('type', 'password'))
                        ->schema([TextEntry::make('password_details')->label('密码')
                            ->state(fn (RentalApplication $record): array => self::accountFields($record, true))->listWithLineBreaks()])
                        ->modal()->modalSubmitAction(false),
                    Action::make('approve')->label('通过')->color('success')->requiresConfirmation()
                        ->visible(fn (RentalApplication $record) => $record->status === 'pending')
                        ->authorize(fn (): bool => self::canOperate())
                        ->cancelParentActions()
                        ->action(fn (RentalApplication $record, Action $action) => self::review($record, $action, true)),
                    Action::make('reject')->label('拒绝')->color('danger')
                        ->visible(fn (RentalApplication $record) => $record->status === 'pending')
                        ->authorize(fn (): bool => self::canOperate())
                        ->schema([Textarea::make('reason')->label('拒绝原因')->required()->maxLength(1000)])
                        ->cancelParentActions()
                        ->action(fn (RentalApplication $record, Action $action, array $data) => self::review($record, $action, false, $data['reason'])),
                    Action::make('cancel')->label('提前取消')->color('danger')->requiresConfirmation()
                        ->visible(fn (RentalApplication $record): bool => $record->status === 'active')
                        ->authorize(fn (): bool => self::canOperate())->cancelParentActions()
                        ->action(function (RentalApplication $record, Action $action): void {
                            try {
                                app(RentalWorkflow::class)->cancel($record->id, (int) Filament::auth()->id());
                                Notification::make()->title('订单已取消')->success()->send();
                            } catch (BusinessRule $exception) {
                                Notification::make()->title($exception->getMessage())->danger()->send();
                                $action->halt();
                            }
                        }),
                ]),
        ]);
    }

    private static function canOperate(): bool
    {
        $administrator = Filament::auth()->user();

        return $administrator instanceof Administrator && $administrator->allows('rentals.manage');
    }

    private static function accountFields(RentalApplication $record, bool $passwordsOnly = false): array
    {
        if (! self::canOperate()) {
            return [];
        }
        $data = $record->account_data;

        return collect($record->application_fields)->filter(fn (array $field): bool => ! $passwordsOnly || $field['type'] === 'password')
            ->map(fn (array $field): string => $field['label'].'：'.(! $passwordsOnly && $field['type'] === 'password'
                ? '••••••••' : ($data[$field['key']] ?? '—')))->all();
    }

    private static function review(RentalApplication $record, Action $action, bool $approved, ?string $reason = null): void
    {
        try {
            app(RentalWorkflow::class)->review($record->id, (int) Filament::auth()->id(), $approved, $reason);
            Notification::make()->title('审核结果已保存')->success()->send();
        } catch (BusinessRule $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();
            $action->halt();
        }
    }

    public static function getPages(): array
    {
        return ['index' => ListRentalApplications::route('/')];
    }
}
