<?php

namespace App\Filament\Resources\Payments;

use App\Filament\AdminResource;
use App\Filament\Resources\Payments\Pages\ManageDepositMethods;
use App\Models\DepositMethod;
use App\Models\PaymentNetwork;
use App\Services\ChainAddress;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;

class DepositMethodResource extends AdminResource
{
    protected static ?string $model = DepositMethod::class;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $modelLabel = '充值代币合约';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('network')->label('网络')
                ->options(fn (): array => PaymentNetwork::query()->orderBy('code')->pluck('code', 'code')->all())
                ->required()->exists(PaymentNetwork::class, 'code')->disabledOn('edit'),
            Select::make('token')->label('代币')->options(['USDT' => 'USDT'])->default('USDT')->required()->disabledOn('edit')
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
        ])->recordActions([
            EditAction::make(),
            DeleteAction::make()->label('删除')->modalHeading(fn (DepositMethod $record): string => "删除 {$record->token} · {$record->network} 充值合约")
                ->modalSubmitActionLabel('删除')
                ->modalDescription(fn (DepositMethod $record): string => "合约地址 {$record->contract}")
                ->successNotificationTitle('充值代币合约已删除')
                ->failureNotificationTitle('无法删除充值代币合约')
                ->failureNotificationBody('此合约已有充值或到账查询记录，可编辑并停用此合约。')
                ->using(fn (DepositMethod $record): bool => DepositMethod::query()->whereKey($record->getKey())
                    ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('deposits')->whereColumn('deposit_method_id', 'deposit_methods.id'))
                    ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('deposit_checks')->whereColumn('deposit_method_id', 'deposit_methods.id'))
                    ->delete() === 1),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageDepositMethods::route('/')];
    }
}
