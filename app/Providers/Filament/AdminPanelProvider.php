<?php

namespace App\Providers\Filament;

use App\Filament\Pages\AdminAppAuthentication;
use App\Filament\Pages\AdminLogin;
use App\Filament\Pages\Overview;
use App\Http\Middleware\EnforceAdminSession;
use App\Support\AdminWorkspace;
use Filament\Navigation\NavigationGroup;
use Filament\Actions\Action;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->authGuard('admin')
            ->login(AdminLogin::class)
            ->multiFactorAuthentication(AdminAppAuthentication::make())
            ->userMenuItems([
                Action::make('account-security')->label('账号安全')->url(fn () => route('admin.security.setup')),
            ])
            ->navigationGroups(collect(AdminWorkspace::groupIcons())->map(
                fn (string $icon, string $label) => NavigationGroup::make($label)->icon($icon)
                    ->collapsed(fn (NavigationGroup $group): bool => ! $group->isActive())->collapsible(),
            )->values()->all())
            ->colors([
                'primary' => Color::Blue,
            ])
            ->renderHook(PanelsRenderHook::STYLES_AFTER, fn () => view('filament.operations-styles'))
            ->renderHook(PanelsRenderHook::TOPBAR_LOGO_AFTER, fn () => view('filament.workspace.topbar'))
            ->renderHook(PanelsRenderHook::TOPBAR_END, fn () => view('filament.workspace.search'))
            ->renderHook(PanelsRenderHook::CONTENT_BEFORE, fn () => view('filament.workspace.tabs'))
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Overview::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                EnforceAdminSession::class,
                Authenticate::class,
            ], isPersistent: true);
    }
}
