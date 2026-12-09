<?php

namespace App\Filament\Resources\ShopItemResource\Pages;

use App\Filament\Forms\ProseEditor;
use App\Filament\Resources\Pages\RecordOperationForm;
use App\Filament\Resources\ShopItemResource;
use App\Models\RentalAccount;
use App\Services\ShopWorkflow;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

class DeliverShopItem extends RecordOperationForm
{
    protected static string $resource = ShopItemResource::class;

    protected static ?string $title = '分配账号并交付';

    public static function canAccess(array $parameters = []): bool
    {
        return Filament::auth()->user()?->allows('rentals.manage') ?? false;
    }

    protected function canOperate(): bool
    {
        return static::canAccess();
    }

    protected function fields(): array
    {
        return [
            Select::make('rental_account_id')->label('邮箱账号')
                ->placeholder('选择闲置账号或输入邮箱搜索')
                ->searchPrompt('输入部分邮箱地址搜索')
                ->noSearchResultsMessage('没有匹配的闲置账号')
                ->searchable()->live()->required()
                ->afterStateUpdated(fn (Set $set) => $set('app_password', null))
                ->options(fn (): array => $this->accountOptions())
                ->getSearchResultsUsing(fn (string $search): array => $this->accountOptions($search))
                ->getOptionLabelUsing(fn ($value): ?string => RentalAccount::query()->whereKey($value)->where('status', 'idle')->value('email')),
            TextInput::make('app_password')->label('应用密码')->password()->revealable()->maxLength(255)
                ->visible(fn (Get $get): bool => filled($get('rental_account_id')) && blank(RentalAccount::query()
                    ->where('status', 'idle')->find($get('rental_account_id'))?->application?->mailbox_credentials['app_password'] ?? null))
                ->required(),
            ProseEditor::plain('notes', 3000)->label('补充说明'),
        ];
    }

    protected function perform(array $data): void
    {
        app(ShopWorkflow::class)->deliver($this->record->id, (int) Filament::auth()->id(),
            (int) $data['rental_account_id'], $data['app_password'] ?? null, $data['notes'] ?? null);
    }

    private function accountOptions(string $search = ''): array
    {
        return RentalAccount::query()->where('status', 'idle')
            ->when($search !== '', fn ($query) => $query->whereLike('email', '%'.$search.'%'))
            ->orderBy('email')->orderBy('id')->limit(50)->pluck('email', 'id')->all();
    }

    protected function successTitle(): string
    {
        return '账号已交付';
    }
}
