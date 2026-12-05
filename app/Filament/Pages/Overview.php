<?php

namespace App\Filament\Pages;

use App\Services\AdminOverview;
use Filament\Pages\Dashboard;

class Overview extends Dashboard
{
    protected static ?string $title = '数据概览';

    protected string $view = 'filament.pages.overview';

    public function getExtraBodyAttributes(): array
    {
        return ['class' => 'ops-page ops-overview'];
    }

    public function mount(): void
    {
        if (! auth('admin')->user()?->allows('dashboard.view')) {
            $this->redirect(\App\Filament\Resources\MemberResource::getUrl());
        }
    }

    public function getViewData(): array
    {
        $summary = app(AdminOverview::class)->summarize();
        if (! auth('admin')->user()?->allows('funds.view')) {
            unset($summary['deposits'], $summary['withdrawals']);
        }
        return ['summary' => $summary];
    }
}
