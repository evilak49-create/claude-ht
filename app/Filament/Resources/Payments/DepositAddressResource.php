<?php

namespace App\Filament\Resources\Payments;

use App\Filament\AdminResource;
use App\Filament\Resources\Payments\Pages\ManageDepositAddresses;
use App\Models\DepositAddress;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class DepositAddressResource extends AdminResource
{
    protected static ?string $model = DepositAddress::class;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $modelLabel = '会员充值地址';

    public static function table(Table $table): Table
    {
        return $table->defaultSort('id', 'desc')->columns([
            TextColumn::make('user.name')->label('会员')->searchable(),
            TextColumn::make('user_id')->label('会员编号')->searchable(),
            TextColumn::make('network')->label('网络'),
            TextColumn::make('address')->label('充值地址')->searchable()->copyable(),
            TextColumn::make('custody_status')->label('自有签名状态')->badge()
                ->state(fn (DepositAddress $record): string => $record->custody_key_reference ? '已核对' : '待核对'),
            TextColumn::make('created_at')->label('分配时间')->dateTime(),
        ])->filters([SelectFilter::make('network')->label('网络')->options(['TRC20' => 'TRC20', 'BEP20' => 'BEP20'])]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageDepositAddresses::route('/')];
    }
}
