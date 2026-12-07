<?php

namespace App\Filament\Resources;

use App\Filament\AdminResource;
use App\Filament\AdminStatus;
use App\Filament\Resources\ShopItemResource\Pages\DeliverShopItem;
use App\Filament\Resources\ShopItemResource\Pages\ListShopItems;
use App\Models\ShopItem;
use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ShopItemResource extends AdminResource
{
    protected static ?string $model = ShopItem::class;

    protected static ?string $modelLabel = '购买记录';

    protected static ?string $pluralModelLabel = '购买记录';

    protected static string|\UnitEnum|null $navigationGroup = '出租管理';

    protected static ?int $navigationSort = 30;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['shopOrder.user', 'rentalApplication']);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('order_no')->label('订单编号')->searchable()->copyable(),
            TextColumn::make('shopOrder.order_no')->label('购买单号')->searchable()->copyable()->toggleable(),
            TextColumn::make('shopOrder.user.phone')->label('会员账号')->searchable(['phone', 'name'])
                ->state(fn (ShopItem $record): ?string => $record->shopOrder?->user?->phone ?: $record->shopOrder?->user?->name)
                ->url(fn (ShopItem $record): ?string => MemberResource::detailUrl($record->shopOrder?->user)),
            TextColumn::make('shopOrder.project_name')->label('商品')->searchable(),
            TextColumn::make('shopOrder.unit_price_cents')->label('成交单价')->money('USD', divideBy: 100),
            TextColumn::make('shopOrder.pickup_fee_cents')->label('提货费')->money('USD', divideBy: 100),
            TextColumn::make('state')->label('状态')->badge()->formatStateUsing(fn (ShopItem $record) => ShopItem::STATES[$record->status()])
                ->color(fn (ShopItem $record) => AdminStatus::color(ShopItem::STATES[$record->status()])),
            TextColumn::make('shopOrder.created_at')->label('购买时间')->dateTime(timezone: 'Asia/Singapore')->sortable(),
            TextColumn::make('pickup_requested_at')->label('申请提货时间')->dateTime(timezone: 'Asia/Singapore')->sortable(),
            TextColumn::make('delivered_at')->label('交付时间')->dateTime(timezone: 'Asia/Singapore')->sortable(),
        ])->filters([
            SelectFilter::make('state')->label('处理进度')->options([
                'awaiting_delivery' => '待交付', 'delivered' => '已交付', 'owned' => '已购买', 'rented' => '已托管', 'cancelled' => '已取消',
            ])->query(fn (Builder $query, array $data): Builder => $query
                ->when($data['value'] ?? null, fn (Builder $items, string $state) => $items->where('state', $state))),
        ])->recordActions([
            Action::make('deliver')->label('分配账号并交付')
                ->visible(fn (ShopItem $record) => $record->state === 'awaiting_delivery')
                ->authorize(fn () => DeliverShopItem::canAccess())
                ->url(fn (ShopItem $record): string => self::getUrl('deliver', ['record' => $record])),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListShopItems::route('/'), 'deliver' => DeliverShopItem::route('/{record}/deliver')];
    }
}
