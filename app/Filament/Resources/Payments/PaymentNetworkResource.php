<?php

namespace App\Filament\Resources\Payments;

use App\Filament\Resources\Payments\Pages\ManagePaymentNetworks;
use App\Models\PaymentNetwork;
use App\Services\ChainAddress;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PaymentNetworkResource extends Resource
{
    protected static ?string $model = PaymentNetwork::class;

    protected static string|\UnitEnum|null $navigationGroup = '资金管理';

    protected static ?string $modelLabel = '充值网络';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('code')->label('网络')->disabled(),
            Toggle::make('enabled')->label('开放会员充值'),
            TextInput::make('sweep_address')->label('平台归集地址')->maxLength(64)
                ->rule(fn (PaymentNetwork $record) => ChainAddress::rule($record->code))
                ->dehydrateStateUsing(fn (?string $state, PaymentNetwork $record) => $state ? ChainAddress::normalize($record->code, $state) : null),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('code')->label('网络'),
            IconColumn::make('enabled')->label('开放会员充值')->boolean(),
            TextColumn::make('sweep_address')->label('平台归集地址')->copyable(),
        ])->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManagePaymentNetworks::route('/')];
    }
}
