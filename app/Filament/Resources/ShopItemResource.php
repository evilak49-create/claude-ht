<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ShopItemResource\Pages\ListShopItems;
use App\Models\Administrator;
use App\Models\ShopItem;
use App\Services\BusinessRule;
use App\Services\ShopWorkflow;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ShopItemResource extends Resource
{
    protected static ?string $model = ShopItem::class;

    protected static ?string $modelLabel = '商城购买记录';

    protected static ?string $pluralModelLabel = '商城购买记录';

    protected static string|\UnitEnum|null $navigationGroup = '出租管理';

    protected static ?int $navigationSort = 30;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['shopOrder.user', 'rentalApplication']);
    }

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')->columns([
            TextColumn::make('order_no')->label('订单编号')->searchable()->copyable(),
            TextColumn::make('shopOrder.order_no')->label('购买单号')->searchable()->copyable()->toggleable(),
            TextColumn::make('shopOrder.user.phone')->label('会员手机')->searchable(),
            TextColumn::make('shopOrder.project_name')->label('商品')->searchable(),
            TextColumn::make('shopOrder.unit_price_cents')->label('成交单价')->money('USD', divideBy: 100),
            TextColumn::make('shopOrder.pickup_fee_cents')->label('提货费')->money('USD', divideBy: 100),
            TextColumn::make('state')->label('状态')->badge()->formatStateUsing(fn (ShopItem $record) => ShopItem::STATES[$record->status()]),
            TextColumn::make('shopOrder.created_at')->label('购买时间')->dateTime(timezone: 'Asia/Singapore')->sortable(),
            TextColumn::make('pickup_requested_at')->label('申请提货时间')->dateTime(timezone: 'Asia/Singapore')->sortable(),
            TextColumn::make('delivered_at')->label('交付时间')->dateTime(timezone: 'Asia/Singapore')->sortable(),
        ])->filters([
            SelectFilter::make('state')->label('处理进度')->options([
                'awaiting_delivery' => '待交付', 'delivered' => '已交付', 'owned' => '已购买', 'rented' => '已托管', 'cancelled' => '已取消',
            ])->query(fn (Builder $query, array $data): Builder => $query
                ->when($data['value'] ?? null, fn (Builder $items, string $state) => $items->where('state', $state))
                ->when(($data['value'] ?? null) === 'awaiting_delivery', fn (Builder $items) => $items->orderBy('pickup_requested_at'))),
        ])->recordActions([
            Action::make('deliver')->label('分配账号并交付')
                ->visible(fn (ShopItem $record) => $record->state === 'awaiting_delivery')
                ->authorize(fn () => Filament::auth()->user() instanceof Administrator && Filament::auth()->user()->allows('rentals.manage'))
                ->schema([
                    TextInput::make('account')->label('账号')->required()->maxLength(255),
                    TextInput::make('password')->label('密码')->password()->revealable()->required()->maxLength(255),
                    Textarea::make('notes')->label('补充说明')->maxLength(3000),
                ])
                ->action(function (ShopItem $record, Action $action, array $data): void {
                    try {
                        $details = implode("\n", array_filter([
                            '账号：'.$data['account'], '密码：'.$data['password'],
                            blank($data['notes'] ?? null) ? null : '补充说明：'.$data['notes'],
                        ]));
                        app(ShopWorkflow::class)->deliver($record->id, (int) Filament::auth()->id(), $details);
                        Notification::make()->title('账号已交付')->success()->send();
                    } catch (BusinessRule $error) {
                        Notification::make()->title($error->getMessage())->danger()->send();
                        $action->halt();
                    }
                }),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListShopItems::route('/')];
    }
}
