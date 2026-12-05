<?php

namespace App\Filament\Resources\Payments;

use App\Filament\Resources\Payments\Pages\ManageDepositMethods;
use App\Models\DepositMethod;
use App\Services\ChainAddress;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;

class DepositMethodResource extends Resource
{
    protected static ?string $model = DepositMethod::class;

    protected static string|\UnitEnum|null $navigationGroup = '资金管理';

    protected static ?string $modelLabel = '充值代币合约';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('network')->label('网络')->options(['TRC20' => 'TRC20', 'BEP20' => 'BEP20'])->required()->disabledOn('edit'),
            Select::make('token')->label('代币')->options(['USDT' => 'USDT', 'USDC' => 'USDC'])->required()->disabledOn('edit')
                ->unique(modifyRuleUsing: fn (Unique $rule, Get $get) => $rule->where('network', $get('network'))),
            TextInput::make('contract')->label('代币合约')->required()->maxLength(64)->disabledOn('edit')
                ->rules([
                    fn (Get $get) => ChainAddress::rule((string) $get('network')),
                    fn (Get $get) => function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                        $network = (string) $get('network');
                        if (is_string($value) && DepositMethod::query()->where('network', $network)
                            ->where('contract', ChainAddress::normalize($network, $value))->exists()) {
                            $fail('该网络已配置此代币合约。');
                        }
                    },
                ])
                ->dehydrateStateUsing(fn (string $state, Get $get) => ChainAddress::normalize((string) $get('network'), $state)),
            TextInput::make('confirmations')->label('入账所需确认数')->required()->integer()->minValue(1)->maxValue(65000),
            Toggle::make('enabled')->label('开放会员充值'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('token')->label('代币'),
            TextColumn::make('network')->label('网络'),
            TextColumn::make('contract')->label('合约')->copyable(),
            TextColumn::make('confirmations')->label('入账所需确认数'),
            IconColumn::make('enabled')->label('开放会员充值')->boolean(),
        ])->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageDepositMethods::route('/')];
    }
}
