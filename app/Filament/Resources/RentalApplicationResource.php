<?php

namespace App\Filament\Resources;

use App\Filament\Resources\RentalApplicationResource\Pages\ListRentalApplications;
use App\Models\Administrator;
use App\Models\RentalApplication;
use App\Services\BusinessRule;
use App\Services\RentalWorkflow;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class RentalApplicationResource extends Resource
{
    protected static ?string $model = RentalApplication::class;

    protected static ?string $modelLabel = '出租审核';

    protected static ?string $pluralModelLabel = '出租申请';

    protected static string|\UnitEnum|null $navigationGroup = '出租与商城';

    protected static ?int $navigationSort = 20;

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('order_no')->label('订单编号')->searchable()->copyable(),
            TextColumn::make('user.phone')->label('会员手机')->searchable(),
            TextColumn::make('project_name')->label('项目')->searchable(),
            TextColumn::make('status')->label('状态')->badge()->formatStateUsing(fn (string $state) => RentalApplication::STATUSES[$state]),
            TextColumn::make('daily_cents')->label('每日租金')->money('USD', divideBy: 100),
            TextColumn::make('paid_days')->label('发放进度')->formatStateUsing(fn (int $state, RentalApplication $record) => "$state / $record->days"),
            TextColumn::make('review_reason')->label('拒绝原因')->limit(35)->toggleable(),
            TextColumn::make('created_at')->label('提交时间')->dateTime(timezone: 'Asia/Singapore')->sortable(),
        ])->defaultSort('id', 'desc')->filters([
            SelectFilter::make('status')->label('状态')->options(RentalApplication::STATUSES),
        ])->recordActions([
            Action::make('details')->label('查看账号资料')
                ->authorize(fn () => Filament::auth()->user() instanceof Administrator)
                ->schema([
                    TextEntry::make('account_details')->label('账号资料')->state(function (RentalApplication $record): array {
                        return collect($record->application_fields)->map(
                            fn (array $field) => $field['label'].'：'.($record->account_data[$field['key']] ?? '—'),
                        )->all();
                    })->listWithLineBreaks()->placeholder('无申请字段'),
                    TextEntry::make('terms_version')->label('条款版本'),
                ])->modalSubmitAction(false),
            Action::make('approve')->label('通过')->color('success')->requiresConfirmation()
                ->visible(fn (RentalApplication $record) => $record->status === 'pending')
                ->authorize(fn () => Filament::auth()->user() instanceof Administrator)
                ->action(fn (RentalApplication $record, Action $action) => self::review($record, $action, true)),
            Action::make('reject')->label('拒绝')->color('danger')
                ->visible(fn (RentalApplication $record) => $record->status === 'pending')
                ->authorize(fn () => Filament::auth()->user() instanceof Administrator)
                ->schema([Textarea::make('reason')->label('拒绝原因')->required()->maxLength(1000)])
                ->action(fn (RentalApplication $record, Action $action, array $data) => self::review($record, $action, false, $data['reason'])),
        ]);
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
