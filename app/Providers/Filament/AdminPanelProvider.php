<?php

namespace App\Providers\Filament;

use App\Filament\Admin\Pages\Tenancy\EditCompanyProfile;
use App\Filament\Admin\Pages\Tenancy\RegisterCompany;
use App\Http\Middleware\SetLocale;
use App\Models\Company;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\MenuItem;
use Filament\Navigation\NavigationGroup;
use Filament\Pages;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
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
            ->login(\App\Filament\Admin\Pages\Auth\Login::class)
            ->profile(\App\Filament\Admin\Pages\Auth\EditProfile::class)
            ->brandName(fn () => __('Business Balance'))
            ->colors([
                'primary' => Color::hex('#0f766e'),
                'gray' => Color::Slate,
                'danger' => Color::Rose,
                'warning' => Color::Amber,
                'success' => Color::Emerald,
                'info' => Color::Sky,
            ])
            ->font('IBM Plex Sans Arabic')
            ->sidebarCollapsibleOnDesktop()
            ->sidebarWidth("17rem")
            ->spa()
            ->databaseNotifications(false)
            ->tenant(Company::class, slugAttribute: 'slug')
            ->tenantRegistration(RegisterCompany::class)
            ->tenantProfile(EditCompanyProfile::class)
            ->navigationGroups([
                NavigationGroup::make()->label(fn () => __('Sales'))->collapsed(),
                NavigationGroup::make()->label(fn () => __('Purchases'))->collapsed(),
                NavigationGroup::make()->label(fn () => __('Cash & banks'))->collapsed(),
                NavigationGroup::make()->label(fn () => __('Inventory'))->collapsed(),
                NavigationGroup::make()->label(fn () => __('Accounting'))->collapsed(),
                NavigationGroup::make()->label(fn () => __('Reports'))->collapsed(),
                NavigationGroup::make()->label(fn () => __('Control and reconciliation'))->collapsed(),
                NavigationGroup::make()->label(fn () => __('Government relations and vehicles'))->collapsed(),
                NavigationGroup::make()->label(fn () => __('Configuration'))->collapsed(),
            ])
            ->userMenuItems([
                MenuItem::make()
                    ->label(fn () => app()->getLocale() === 'ar' ? 'English' : 'العربية')
                    ->icon('heroicon-o-language')
                    ->url(fn () => route('locale.switch', app()->getLocale() === 'ar' ? 'en' : 'ar')),
                MenuItem::make()
                    ->label(fn () => __('Two-step verification'))
                    ->icon('heroicon-o-shield-check')
                    ->url(fn () => \Filament\Facades\Filament::getTenant() ? \App\Filament\Admin\Pages\TwoFactor::getUrl() : null)
                    ->visible(fn () => (bool) \Filament\Facades\Filament::getTenant()),
            ])
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('filament.components.styles'))
            ->renderHook(PanelsRenderHook::PAGE_START, fn () => view('filament.components.print-letterhead'))
            ->renderHook(PanelsRenderHook::GLOBAL_SEARCH_BEFORE, fn () => view('filament.components.fiscal-year-badge'))
            ->renderHook(PanelsRenderHook::USER_MENU_BEFORE, fn () => \Filament\Facades\Filament::getTenant() ? \Illuminate\Support\Facades\Blade::render('@include(\'filament.components.fullscreen-button\') @include(\'filament.components.calculator-button\') @livewire(\App\Livewire\ReminderBell::class) @livewire(\App\Livewire\ChatBell::class)') : '')
            ->renderHook(PanelsRenderHook::BODY_END, fn () => \Filament\Facades\Filament::getTenant() ? new \Illuminate\Support\HtmlString(view('filament.components.calculator')->render().view('filament.components.chart-snapshot')->render()) : '')
            ->renderHook(PanelsRenderHook::BODY_END, fn () => view('filament.components.session-expiry'))
            ->discoverResources(in: app_path('Filament/Admin/Resources'), for: 'App\\Filament\\Admin\\Resources')
            ->discoverPages(in: app_path('Filament/Admin/Pages'), for: 'App\\Filament\\Admin\\Pages')
            ->pages([Pages\Dashboard::class])
            ->discoverWidgets(in: app_path('Filament/Admin/Widgets'), for: 'App\\Filament\\Admin\\Widgets')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                SetLocale::class,
            ])
            ->authMiddleware([Authenticate::class, \App\Http\Middleware\EnsureTwoFactorPassed::class], isPersistent: true);
    }
}
