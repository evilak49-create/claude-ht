<?php

namespace App\Filament\Pages;

use App\Models\SystemConfiguration;
use App\Services\RentalOutlook;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Validation\ValidationException;

class AuthorizationSettings extends SystemSettingsPage
{
    protected static ?string $title = '授权配置';

    public function mount(RentalOutlook $outlook): void
    {
        $this->form->fill(['client_id' => $outlook->settings()['client_id'] ?? null]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->statePath('data')->components([
            Section::make('Outlook 邮箱授权')->schema([
                TextInput::make('client_id')->label('应用程序（客户端）ID')->required()->rule('uuid'),
                TextInput::make('client_secret')->label('客户端密钥')->password()->maxLength(500)
                    ->helperText('首次配置请输入密钥。应用 ID 未变更时，留空保留原密钥。'),
                TextEntry::make('redirect_uri')->label('Microsoft Entra 回调地址')
                    ->state(fn () => app(RentalOutlook::class)->redirectUri())->copyable(),
            ]),
        ]);
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);
        $data = $this->form->getState();
        $current = app(RentalOutlook::class)->settings();
        if (blank($data['client_secret'])) {
            if ($data['client_id'] !== ($current['client_id'] ?? null) || blank($current['client_secret'] ?? null)) {
                throw ValidationException::withMessages(['data.client_secret' => '请填写对应应用的客户端密钥。']);
            }
            $data['client_secret'] = $current['client_secret'];
        }
        SystemConfiguration::write(RentalOutlook::CONFIGURATION, $data);
        $this->data['client_secret'] = null;
        Notification::make()->title('Outlook 授权配置已保存')->success()->send();
    }
}
