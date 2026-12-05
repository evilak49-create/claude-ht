<?php

namespace App\Filament\Pages;

use App\Support\AdminAccess;
use Filament\Pages\Page;
use UnitEnum;

abstract class SystemSettingsPage extends Page
{
    protected static string|UnitEnum|null $navigationGroup = '系统管理';

    protected string $view = 'filament.pages.system-settings';

    public array $data = [];

    public static function canAccess(): bool
    {
        return AdminAccess::allows('system.manage');
    }

    abstract public function save(): void;

    public function saveLabel(): string
    {
        return '保存设置';
    }
}
