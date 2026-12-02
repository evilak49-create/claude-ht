<?php

namespace App\Filament\Resources\Payments;

use App\Filament\Resources\Payments\Pages\ManageWithdrawalSettings;
use App\Models\WithdrawalSetting;
use App\Services\Payments;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class WithdrawalSettingResource extends Resource
{
    protected static ?string $model = WithdrawalSetting::class;

    protected static string|\UnitEnum|null $navigationGroup = '资金';

    protected static ?string $modelLabel = 'USDT 提现设置';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Toggle::make('enabled')->label('开放会员提现（USDT · BEP20）'),
            TextInput::make('minimum_cents')->label('最低提现金额（分）')->required()->integer()->minValue(1)->maxValue(Payments::MAX_AMOUNT_CENTS),
            TextInput::make('fee_cents')->label('固定手续费（分）')->required()->integer()->minValue(0)->maxValue(Payments::MAX_AMOUNT_CENTS),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            IconColumn::make('enabled')->label('开放会员提现')->boolean(),
            TextColumn::make('minimum_cents')->label('最低提现金额')->money('USD', divideBy: 100),
            TextColumn::make('fee_cents')->label('固定手续费')->money('USD', divideBy: 100),
        ])->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageWithdrawalSettings::route('/')];
    }
}
