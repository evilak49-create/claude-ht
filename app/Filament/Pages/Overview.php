<?php

namespace App\Filament\Pages;

use App\Services\AdminOverview;
use Carbon\CarbonImmutable;
use Filament\Pages\Dashboard;

class Overview extends Dashboard
{
    protected static ?string $title = '数据概览';

    protected string $view = 'filament.pages.overview';

    public function getExtraBodyAttributes(): array
    {
        return ['class' => 'ops-page ops-overview'];
    }

    public static function shouldRegisterNavigation(): bool
    {
        return auth('admin')->user()?->allows('dashboard.view') ?? false;
    }

    public function mount(): void
    {
        if (! auth('admin')->user()?->allows('dashboard.view')) {
            $this->redirect(\App\Filament\Resources\MemberResource::getUrl());
        }
    }

    public function getViewData(): array
    {
        $overview = app(AdminOverview::class);
        $now = CarbonImmutable::now();
        $summary = $overview->summarize($now);
        if (! auth('admin')->user()?->allows('funds.view')) {
            unset($summary['deposits'], $summary['withdrawals']);
        }
        return ['summary' => $summary, 'trend' => $overview->trend($now)];
    }
}
