<?php

namespace App\Filament\Resources;

use App\Filament\Resources\InvestmentOrderResource\Pages\ListInvestmentOrders;
use App\Models\Administrator;
use App\Models\InvestmentOrder;
use App\Services\BusinessRule;
use App\Services\RentalWorkflow;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class InvestmentOrderResource extends Resource
{
    protected static ?string $model = InvestmentOrder::class;

    protected static ?string $modelLabel = '投资订单';

    protected static ?string $pluralModelLabel = '投资订单';

    protected static string|\UnitEnum|null $navigationGroup = '出租与投资';

    protected static ?int $navigationSort = 40;

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('id')->label('订单编号')->searchable(),
            TextColumn::make('user.phone')->label('会员手机')->searchable(),
            TextColumn::make('project_name')->label('项目')->searchable(),
            TextColumn::make('status')->label('状态')->badge()->formatStateUsing(fn (string $state) => InvestmentOrder::STATUSES[$state]),
            TextColumn::make('shares')->label('份数'),
            TextColumn::make('price_cents')->label('每份投入')->money('USD', divideBy: 100)->toggleable(),
            TextColumn::make('daily_cents')->label('每份每日到账')->money('USD', divideBy: 100)->toggleable(),
            TextColumn::make('paid_days')->label('发放进度')->formatStateUsing(fn (int $state, InvestmentOrder $record) => "$state / $record->days"),
            TextColumn::make('received_cents')->label('已到账')->money('USD', divideBy: 100),
            TextColumn::make('exception_reason')->label('异常原因')->limit(35)->toggleable(),
            TextColumn::make('created_at')->label('投资时间')->dateTime(timezone: 'Asia/Singapore')->sortable(),
        ])->defaultSort('id', 'desc')->filters([
            SelectFilter::make('status')->label('状态')->options(InvestmentOrder::STATUSES),
        ])->recordActions([
            Action::make('pause')->label('标记异常')->color('danger')
                ->visible(fn (InvestmentOrder $record) => $record->status === 'active')
                ->authorize(fn () => Filament::auth()->user() instanceof Administrator)
                ->schema([Textarea::make('reason')->label('异常原因')->required()->maxLength(1000)])
                ->action(fn (InvestmentOrder $record, Action $action, array $data) => self::changeStatus($record, $action, $data['reason'])),
            Action::make('resume')->label('恢复发放')->color('success')->requiresConfirmation()
                ->visible(fn (InvestmentOrder $record) => $record->status === 'exception')
                ->authorize(fn () => Filament::auth()->user() instanceof Administrator)
                ->action(fn (InvestmentOrder $record, Action $action) => self::changeStatus($record, $action, null)),
        ]);
    }

    private static function changeStatus(InvestmentOrder $record, Action $action, ?string $reason): void
    {
        try {
            app(RentalWorkflow::class)->changeInvestmentStatus($record->id, (int) Filament::auth()->id(), $reason);
            Notification::make()->title('订单状态已更新')->success()->send();
        } catch (BusinessRule $exception) {
            Notification::make()->title($exception->getMessage())->danger()->send();
            $action->halt();
        }
    }

    public static function getPages(): array
    {
        return ['index' => ListInvestmentOrders::route('/')];
    }
}
