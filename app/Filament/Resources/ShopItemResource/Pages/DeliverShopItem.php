<?php

namespace App\Filament\Resources\ShopItemResource\Pages;

use App\Filament\Forms\ProseEditor;
use App\Filament\Resources\Pages\RecordOperationForm;
use App\Filament\Resources\ShopItemResource;
use App\Services\ShopWorkflow;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;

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
            TextInput::make('account')->label('账号')->required()->maxLength(255),
            TextInput::make('password')->label('密码')->password()->revealable()->required()->maxLength(255),
            ProseEditor::plain('notes', 3000)->label('补充说明'),
        ];
    }

    protected function perform(array $data): void
    {
        $details = implode("\n", array_filter([
            '账号：'.$data['account'], '密码：'.$data['password'],
            blank($data['notes'] ?? null) ? null : '补充说明：'.$data['notes'],
        ]));
        app(ShopWorkflow::class)->deliver($this->record->id, (int) Filament::auth()->id(), $details);
    }

    protected function successTitle(): string
    {
        return '账号已交付';
    }
}
