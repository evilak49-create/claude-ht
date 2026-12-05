<?php

namespace App\Filament\Pages;

use App\Models\SystemConfiguration;
use App\Services\DepositChecks;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

class DepositQuerySettings extends Page
{
    protected static ?string $title = '收款查询设置';
    protected static string|\UnitEnum|null $navigationGroup = '资金管理';
    protected string $view = 'filament.pages.deposit-query-settings';

    public int $timeoutSeconds = 180;

    public static function canAccess(): bool
    {
        return auth('admin')->user()?->allows('funds.configure') ?? false;
    }

    public function mount(): void
    {
        $this->timeoutSeconds = DepositChecks::timeout();
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->validate(['timeoutSeconds' => ['required', 'integer', 'between:15,3600']]);
        SystemConfiguration::write('deposit_check', ['timeout_seconds' => $this->timeoutSeconds]);
        Notification::make()->title('收款查询设置已保存')->success()->send();
    }
}
