<?php

namespace App\Providers\Filament;

use App\Filament\Auth\SecondFactorChallenge;
use App\Filament\Pages\MaintenanceSettings;
use App\Filament\Pages\SystemSettings;
use App\Filament\Widgets\CacheClearWidget;
use App\Filament\Widgets\RevenueChartWidget;
use App\Filament\Widgets\TenantStatsOverviewWidget;
use App\Http\Middleware\RequireSecondFactor;
use App\Http\Responses\LoginResponse;
use App\Support\Settings\SettingsManager;
use Filament\Auth\Http\Responses\Contracts\LoginResponse as LoginResponseContract;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Pages;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Filament\Widgets;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    /**
     * Register services.
     *
     * Overrides LoginResponse: honors a captured `url.intended` ONLY when it
     * falls under this panel's own path (e.g. "/admin/orders/123", captured
     * by Laravel's own auth-middleware interception) — anything else,
     * including a public-site URL left over from
     * App\Support\Auth\IntendedDestination's customer-facing /login flow (see
     * app/docs/features/post-login-return.md), falls back to
     * Filament::getUrl() instead of following it into the admin panel.
     *
     * Until 2026-08-17 this bind pointed at the WRONG (Filament v3) contract
     * namespace, `Filament\Http\Responses\Auth\Contracts\LoginResponse` —
     * which does not exist in v4 at all. `::class` on a non-existent
     * class/interface still compiles (it's just a string), so this silently
     * bound the wrong container key: Filament's own Login page resolves the
     * REAL v4 contract, `Filament\Auth\Http\Responses\Contracts\LoginResponse`,
     * which was never bound here — the vendor default (a bare
     * `redirect()->intended(...)`) ran instead, and our App\Http\Responses\
     * LoginResponse (which ALSO implemented the wrong interface) was fully
     * dead code that would have fataled with "Interface ... not found" had
     * anything ever tried to load it.
     */
    public function register(): void
    {
        parent::register();

        $this->app->bind(LoginResponseContract::class, LoginResponse::class);
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->authenticatedRoutes(fn () => Route::get('/second-factor', SecondFactorChallenge::class)->name('second-factor'))
            ->livewireComponents([SecondFactorChallenge::class])

            // 🎨 COLOR SYSTEM - Medical Precision Turquoise
            ->colors([
                'primary' => [
                    50 => '#E6F4F6',
                    100 => '#CCE9ED',
                    200 => '#99D3DB',
                    300 => '#66BDC9',
                    400 => '#4AA5B0',
                    500 => '#3D8A94',  // Main brand color
                    600 => '#2F6A72',
                    700 => '#224A50',
                    800 => '#162A2E',
                    900 => '#0A0F10',
                ],
                'success' => Color::hex('#34C759'),
                'warning' => Color::hex('#FF9500'),
                'danger' => Color::hex('#FF3B30'),
                'info' => Color::hex('#4AA5B0'),
            ])

            // 🏷️ BRANDING
            // Return null when the tenant hasn't configured a logo, so Filament
            // falls back to the text brandName below instead of a broken <img>.
            ->brandLogo(function () {
                $logo = app(SettingsManager::class)->footerLogo();

                return $logo ? view('filament.brand-logo', ['logo' => $logo]) : null;
            })
            ->darkModeBrandLogo(function () {
                $logo = app(SettingsManager::class)->headerLogo();

                return $logo ? view('filament.brand-logo-dark', ['logo' => $logo]) : null;
            })
            ->brandLogoHeight('2.5rem')
            ->brandName('Registro Admin')

            // 📐 LAYOUT
            ->sidebarCollapsibleOnDesktop(true)
            ->sidebarWidth('16rem')
            ->collapsedSidebarWidth('4rem')
            ->maxContentWidth('full')
            ->darkMode(true)

            // 🔤 TYPOGRAPHY
            ->font('system-ui')

            // 🧭 NAVIGATION - Logical Business Flow
            // Keys MUST match resource $navigationGroup values (lowercase English).
            // NavigationGroup labels display translated Polish names in the sidebar.
            ->navigationGroups([
                'appointments' => NavigationGroup::make(__('navigation.groups.appointments')),
                'content' => NavigationGroup::make(__('navigation.groups.content')),
                'rentals' => NavigationGroup::make(__('navigation.groups.rentals')),
                'vehicles' => NavigationGroup::make(__('navigation.groups.vehicles')),
                'staff' => NavigationGroup::make(__('navigation.groups.staff')),
                'users' => NavigationGroup::make(__('navigation.groups.users')),
                'communication' => NavigationGroup::make(__('navigation.groups.communication')),
                'settings' => NavigationGroup::make(__('navigation.groups.settings')),
                'system' => NavigationGroup::make(__('navigation.groups.system')),
                'reports' => NavigationGroup::make(__('navigation.groups.reports')),
            ])

            // 📄 PAGES & RESOURCES
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                Pages\Dashboard::class,
                SystemSettings::class,
                MaintenanceSettings::class,
            ])

            // 📊 WIDGETS
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([
                Widgets\AccountWidget::class,
                Widgets\FilamentInfoWidget::class,
                TenantStatsOverviewWidget::class,
                RevenueChartWidget::class,
                CacheClearWidget::class,
            ])

            // 🔒 MIDDLEWARE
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
                \App\Http\Middleware\ResolveTenant::class, // Redirect unknown subdomains to root
                \App\Http\Middleware\RequireTenant::class, // 404 when no tenant resolved (root-domain admin access)
            ])
            ->authMiddleware([
                Authenticate::class,
                \App\Http\Middleware\AdminMaintenanceCheck::class, // Maintenance: super-admin passes; admin too on a dedicated stack (TENANT_SLUG); staff blocked
            ])
            // A super-admin here needs the phone code too (see the class); company staff are not affected.
            ->authMiddleware([RequireSecondFactor::class], isPersistent: true)

            // Login screen -> existing /password/reset flow (resources/views/filament/auth/forgot-password-link.blade.php)
            ->renderHook(
                PanelsRenderHook::AUTH_LOGIN_FORM_AFTER,
                fn (): View => view('filament.auth.forgot-password-link'),
            )

            // 🎨 CUSTOM CSS + JS - Filament dark mode utilities, ApexCharts Alpine components
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): HtmlString => new HtmlString(
                    '<link rel="stylesheet" href="'.\Illuminate\Support\Facades\Vite::asset('resources/css/filament/admin.css').'">'
                    .'<script type="module" src="'.\Illuminate\Support\Facades\Vite::asset('resources/js/filament-admin.js').'"></script>'
                    .'
                    <style>
                        /* Hide image editor button - feature reserved for premium */
                        .no-edit-icon .filepond--action-edit-item {
                            display: none !important;
                        }
                    </style>
                    '
                )
            );
    }
}
