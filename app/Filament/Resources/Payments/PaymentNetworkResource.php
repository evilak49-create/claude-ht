<?php

namespace App\Filament\Resources\Payments;

use App\Filament\AdminResource;
use App\Filament\Resources\Payments\Pages\ManagePaymentNetworks;
use App\Models\PaymentNetwork;
use App\Services\ChainAddress;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PaymentNetworkResource extends AdminResource
{
    protected static ?string $model = PaymentNetwork::class;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $modelLabel = '充值网络';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('code')->label('网络')->options(array_combine(PaymentNetwork::CODES, PaymentNetwork::CODES))
                ->required()->in(PaymentNetwork::CODES)->unique()->live()->disabledOn('edit'),
            Toggle::make('enabled')->label('开放会员充值'),
            TextInput::make('sweep_address')->label('平台归集地址')->maxLength(64)
                ->rule(fn (Get $get, ?PaymentNetwork $record) => ChainAddress::rule($record?->code ?? (string) $get('code')))
                ->dehydrateStateUsing(fn (?string $state, Get $get, ?PaymentNetwork $record) => $state
                    ? ChainAddress::normalize($record?->code ?? (string) $get('code'), $state) : null),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('code')->label('网络'),
            IconColumn::make('enabled')->label('开放会员充值')->boolean(),
            TextColumn::make('sweep_address')->label('平台归集地址')->copyable(),
        ])->recordActions([
            EditAction::make(),
            DeleteAction::make()->label('删除')->modalHeading(fn (PaymentNetwork $record): string => "删除 {$record->code} 充值网络")
                ->modalSubmitActionLabel('删除')
                ->modalDescription('删除后，会员端将不再提供此网络的充值方式。')
                ->successNotificationTitle('充值网络已删除')
                ->failureNotificationTitle('无法删除充值网络')
                ->failureNotificationBody('此网络仍关联代币合约、会员充值地址或归集记录。')
                ->using(fn (PaymentNetwork $record): bool => PaymentNetwork::query()->whereKey($record->getKey())
                    ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('deposit_methods')->whereColumn('network', 'payment_networks.code'))
                    ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('deposit_addresses')->whereColumn('network', 'payment_networks.code'))
                    ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('sweep_batches')->whereColumn('network', 'payment_networks.code'))
                    ->delete() === 1),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManagePaymentNetworks::route('/')];
    }
}
