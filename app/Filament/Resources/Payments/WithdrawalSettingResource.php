<?php

namespace App\Filament\Resources\Payments;

use App\Filament\AdminResource;
use App\Filament\Resources\Payments\Pages\ManageWithdrawalSettings;
use App\Models\WithdrawalSetting;
use App\Services\Payments;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class WithdrawalSettingResource extends AdminResource
{
    protected static ?string $model = WithdrawalSetting::class;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $modelLabel = '提现设置';

    public static function canAccess(): bool
    {
        return auth('admin')->user()?->allows('funds.configure') ?? false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('token')->label('币种')->options(['USDT' => 'USDT', 'USDC' => 'USDC'])->required()->disabledOn('edit'),
            Select::make('network')->label('网络')->options(['BEP20' => 'BEP20', 'TRC20' => 'TRC20'])->required()->disabledOn('edit'),
            Toggle::make('enabled')->label('开放会员提现')->default(true),
            TextInput::make('minimum_cents')->label('最低提现金额（分）')->required()->integer()->minValue(1)->maxValue(Payments::MAX_AMOUNT_CENTS),
            Select::make('fee_type')->label('计费方式')->options(['fixed' => '固定', 'percent' => '百分比'])->default('fixed')->required()->live(),
            TextInput::make('fee_cents')->label('固定手续费（分）')->default(0)->required()->integer()->minValue(0)->maxValue(Payments::MAX_AMOUNT_CENTS)->visible(fn (Get $get) => $get('fee_type') === 'fixed'),
            TextInput::make('fee_bps')->label('手续费百分比')->default(0)->numeric()->minValue(0)->maxValue(99.99)->step(0.01)
                ->formatStateUsing(fn ($state) => $state / 100)->dehydrateStateUsing(fn ($state) => (int) round($state * 100))
                ->required()->visible(fn (Get $get) => $get('fee_type') === 'percent'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('token')->label('币种'),
            TextColumn::make('network')->label('网络'),
            IconColumn::make('enabled')->label('开放会员提现')->boolean(),
            TextColumn::make('minimum_cents')->label('最低提现金额')->money('USD', divideBy: 100),
            TextColumn::make('fee')->label('手续费')->state(fn (WithdrawalSetting $record) => $record->fee_type === 'percent' ? number_format($record->fee_bps / 100, 2).'%' : number_format($record->fee_cents / 100, 2).' USD'),
        ])->recordActions([
            EditAction::make(),
            DeleteAction::make()->label('删除')->modalHeading(fn (WithdrawalSetting $record): string => "删除 {$record->token} · {$record->network} 手续费规则")
                ->modalDescription('删除后，此币种和网络将暂停接受新的提现申请，直到重新添加并启用规则。')
                ->modalSubmitActionLabel('删除')
                ->successNotificationTitle('手续费规则已删除'),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ManageWithdrawalSettings::route('/')];
    }
}
