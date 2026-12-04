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

    protected static string|\UnitEnum|null $navigationGroup = '出租与商城';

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
            TextColumn::make('pickup_requested_at')->label('申请提货时间')->dateTime(timezone: 'Asia/Singapore')->sortable(),
            TextColumn::make('delivered_at')->label('交付时间')->dateTime(timezone: 'Asia/Singapore')->sortable(),
        ])->filters([
            SelectFilter::make('state')->label('处理进度')->options(['awaiting_delivery' => '待交付', 'delivered' => '已交付']),
        ])->recordActions([
            Action::make('deliver')->label('分配账号并交付')
                ->visible(fn (ShopItem $record) => $record->state === 'awaiting_delivery')
                ->authorize(fn () => Filament::auth()->user() instanceof Administrator)
                ->schema([Textarea::make('details')->label('交付给会员的账号资料')->required()->maxLength(4000)])
                ->action(function (ShopItem $record, Action $action, array $data): void {
                    try {
                        app(ShopWorkflow::class)->deliver($record->id, (int) Filament::auth()->id(), $data['details']);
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
