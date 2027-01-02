<?php

declare(strict_types=1);

namespace App\Providers;

use App\Channels\EmailServiceChannel;
use App\Enums\TemplateKey;
use App\Events\AdminCreatedUser;
use App\Events\AppointmentCancelled;
use App\Events\AppointmentConfirmed;
use App\Events\AppointmentCreated;
use App\Events\AppointmentRescheduled;
use App\Events\OrderAcceptedOffline;
use App\Events\OrderCancelled;
use App\Events\OrderConfirmed;
use App\Events\OrderHandedOver;
use App\Events\OrderPaid;
use App\Events\OrderReturned;
use App\Events\PasswordResetRequested;
use App\Events\RentalCancelled;
use App\Events\TenantRegistered;
use App\Events\UserRegistered;
use App\Http\Controllers\InquiryFormController;
use App\Listeners\LogAuthenticationEvents;
use App\Listeners\RecordAnalyticsOnOrderPaid;
use App\Listeners\SendRentalCancelledNotification;
use App\Models\Appointment;
use App\Models\Location;
use App\Models\Organization;
use App\Models\Page as PageModel;
use App\Models\PortfolioItem;
use App\Models\Post;
use App\Models\ServiceUnit;
use App\Models\User;
use App\Notifications\AdminCreatedUserNotification;
use App\Notifications\AdminOrderCancelledNotification;
use App\Notifications\AppointmentCancelledNotification;
use App\Notifications\AppointmentCreatedNotification;
use App\Notifications\AppointmentRescheduledNotification;
use App\Notifications\NewTenantRegisteredNotification;
use App\Notifications\OrderAcceptedOfflineNotification;
use App\Notifications\OrderCancelledNotification;
use App\Notifications\OrderConfirmedNotification;
use App\Notifications\OrderHandedOverNotification;
use App\Notifications\OrderPaidNotification;
use App\Notifications\OrderReturnedNotification;
use App\Notifications\PasswordResetNotification;
use App\Notifications\SuperAdminPasswordResetNotification;
use App\Notifications\TenantWelcomeNotification;
use App\Notifications\UserRegisteredNotification;
use App\Observers\AppointmentObserver;
use App\Observers\LocationObserver;
use App\Observers\OrganizationObserver;
use App\Observers\PageObserver;
use App\Observers\ServiceLocationStockObserver;
use App\Observers\ServiceUnitObserver;
use App\Observers\SitemapCacheObserver;
use App\Observers\UserObserver;
use App\Services\Email\EmailGatewayInterface;
use App\Services\Email\EmailService;
use App\Services\Email\FakeEmailGateway;
use App\Services\Email\SmtpMailer;
use App\Services\MaintenanceService;
use App\Services\Sms\SmsApiGateway;
use App\Services\Sms\SmsGatewayInterface;
use App\Services\Sms\SmsService;
use App\Support\Email\MailboxKey;
use App\Support\IpBucket;
use App\Support\LocationContext;
use App\Support\Settings\SettingsManager;
use App\Support\TenantUrl;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Register SettingsManager as singleton
        $this->app->singleton(SettingsManager::class);

        // Register MaintenanceService as singleton
        $this->app->singleton(MaintenanceService::class);

        // catalog:import — DNS seam of the SSRF guard (tests bind a fake)
        $this->app->bind(\App\Support\Catalog\HostResolver::class, \App\Support\Catalog\DnsHostResolver::class);

        // Bind EmailGateway interface to appropriate implementation
        // Use FakeEmailGateway in testing to prevent actual SMTP connections
        if ($this->app->environment('testing')) {
            $this->app->bind(EmailGatewayInterface::class, FakeEmailGateway::class);
        } else {
            $this->app->bind(EmailGatewayInterface::class, SmtpMailer::class);
        }

        // Register EmailService as singleton
        $this->app->singleton(EmailService::class);

        // Bind SmsGateway interface to SMSAPI implementation
        $this->app->bind(SmsGatewayInterface::class, SmsApiGateway::class);

        // Register SmsService as singleton
        $this->app->singleton(SmsService::class);

        // Faza 5.5 (86cbahqgn) — request-scoped, NEVER singleton
        // (architecture-models.md explicitly forbids it: a long-lived worker
        // would leak tenant A's activeLocations() cache into tenant B's
        // request, same shape as the navigation-cache bug PR #251 fixed).
        // Before this, `header.blade.php`'s `app(LocationContext::class)`
        // call and any controller's constructor-injected instance were two
        // SEPARATE instances with two separate `$activeLocationsCache`
        // fields — a controller reading `activeLocations()` for its own
        // purposes (product page's "available elsewhere" list) always paid
        // a second `locations` query the header's own switcher had already
        // paid moments earlier in the SAME request. `scoped()` is the
        // container's documented per-request lifecycle — cleared between
        // queue jobs (`Illuminate\Queue\QueueServiceProvider`) exactly like
        // a singleton would leak but a fresh instance wouldn't, and under
        // classic php-fpm (this project, no Octane) it behaves like today's
        // ad-hoc "one instance per request" anyway, since the whole
        // container dies with the request regardless of binding type.
        $this->app->scoped(LocationContext::class);

        // The editor's diagnostics memoise per request (Filament evaluates a closure several times
        // per Livewire request); scoped = the memo is dropped with the request, never shared.
        $this->app->scoped(\App\Support\ContentGrid\ContentGridDiagnostics::class);
        $this->app->scoped(\App\Support\ContentGrid\GridCategoryOptions::class);
        $this->app->scoped(\App\Filament\Support\CategoryBlockDiagnostics::class);

        // Resolved link targets are tenant data memoised for the request: scoped, never a singleton.
        $this->app->scoped(\App\Support\Cms\LinkResolver::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Appointment::observe(AppointmentObserver::class);
        Location::observe(LocationObserver::class);
        Location::observe(ServiceLocationStockObserver::class);
        ServiceUnit::observe(ServiceUnitObserver::class);
        Organization::observe(OrganizationObserver::class);
        PageModel::observe(PageObserver::class);
        PageModel::observe(SitemapCacheObserver::class);
        Post::observe(SitemapCacheObserver::class);
        PortfolioItem::observe(SitemapCacheObserver::class);
        // A rental product's sitemap URL contains its category's slug (offer phase 3).
        \App\Models\Service::observe(SitemapCacheObserver::class);
        \App\Models\RentalCategory::observe(SitemapCacheObserver::class);
        User::observe(UserObserver::class);
        // A menu entry can point at these: their address / visibility changes clear the cached menu.
        \App\Models\RentalCategory::observe(\App\Observers\LinkTargetObserver::class);
        \App\Models\Service::observe(\App\Observers\LinkTargetObserver::class);
        \App\Models\Promotion::observe(\App\Observers\LinkTargetObserver::class);

        // Override mail configuration with database settings
        $this->configureMailFromDatabase();

        // Register event listeners for email notifications
        $this->registerEventListeners();

        // Register GDPR audit logging for authentication events
        Event::subscribe(LogAuthenticationEvents::class);

        // Share global feature flags with all Blade views
        $this->shareFeatureFlags();

        // Share brand design variables with mail views
        $this->shareMailBrandVariables();

        // Register analytics rate limiter — per-IP bucket + per-tenant burst guard
        RateLimiter::for('analytics', function (Request $request): array {
            /** @var \App\Models\Organization|null $tenant */
            $tenant = $request->attributes->get('tenant');

            $limits = [Limit::perMinute(120)->by($request->ip())];

            if ($tenant) {
                $limits[] = Limit::perMinute(600)->by('analytics-tenant:'.$tenant->id);
            }

            return $limits;
        });

        // Checkout submission — only counts attempts that actually created an
        // Order (CheckoutController::submit() marks the request attribute).
        // The abuse vector here is order CREATION (it briefly holds
        // inventory and, for online settlement, calls the P24 gateway), which
        // is already bounded by equipment availability — not a customer
        // iterating through a long, multi-field form's validation errors
        // (PESEL/NIP/REGON checksums, required business fields, three
        // consent checkboxes). Failed-validation and business-rule-rejected
        // (RentalUnavailableException) attempts must not burn the same
        // budget as a real submission. See routes/web.php for the route
        // wiring and the before/after table in the PR description.
        RateLimiter::for('checkout-submit', function (Request $request) {
            $created = fn ($response) => $request->attributes->get('checkout_order_created') === true;

            $limits = [
                Limit::perMinute(10)
                    ->by($request->user()?->id ?: $request->ip())
                    ->after($created),
            ];

            // The order e-mails go to the address typed in the form, so without this anybody could
            // fill a stranger's mailbox with them: counted per mailbox, and per sender because one
            // mailbox can be spelled in many ways. The address of the account itself is not counted,
            // so nobody can lock its owner out by spending the mailbox's share.
            $email = $request->input('customer_email');
            $email = is_string($email) ? trim($email) : '';

            // A longer one is refused by the form, so it is not worth parsing here.
            if ($email !== '' && mb_strlen($email) <= 255 && mb_strtolower($email) !== mb_strtolower((string) $request->user()?->email)) {
                $buckets = [
                    'order-mailbox:'.MailboxKey::for($email) => 10,
                    'order-elsewhere:'.$request->user()?->id => 10,
                    'order-elsewhere-ip:'.IpBucket::for($request->ip()) => 30,
                ];

                foreach ($buckets as $key => $perHour) {
                    $limits[] = Limit::perHour($perHour)
                        ->by($key)
                        ->after($created)
                        ->response(fn () => redirect()->back()->withInput()->withErrors([
                            'customer_email' => __('checkout.too_many_orders_to_address'),
                        ]));
                }
            }

            return $limits;
        });

        $this->registerProfileRateLimiters();

        $this->registerInquiryRateLimiter();

        // Inject $pageType into frontend layout for analytics tracking
        view()->composer('layouts.app', \App\View\Composers\PageTypeComposer::class);

        // Livewire admin/platform tenant isolation — see
        // app/docs/security/patterns/livewire-tenant-isolation.md
        $this->registerLivewireTenantIsolation();
    }

    /**
     * The public inquiry form sends an e-mail to the company, so it is counted per address it
     * comes from (every attempt; stored inquiries per company, so one sender cannot spend the
     * company's notices) and per e-mail typed in (stored only, per company): one mailbox cannot
     * be named from many addresses.
     */
    private function registerInquiryRateLimiter(): void
    {
        RateLimiter::for('service-inquiry', function (Request $request) {
            $tooMany = fn (Request $request, array $headers) => response()->json(
                ['message' => __('services.inquiry.too_many')],
                429,
                Arr::only($headers, 'Retry-After')
            );

            $ip = IpBucket::for($request->ip());
            // The host names the company on a shared stack; a dedicated one has only one.
            $company = config('app.tenant_slug') ?: $request->getHost();
            $stored = fn () => $request->attributes->get(InquiryFormController::STORED) === true;

            $limits = [
                Limit::perMinute(5)->by('ip:'.$ip)->response($tooMany),
                Limit::perHour(30)->by('ip-hour:'.$ip)->response($tooMany),
                Limit::perHour(10)->by('stored-hour:'.$company.':'.$ip)->after($stored)->response($tooMany),
                Limit::perDay(30)->by('stored-day:'.$company.':'.$ip)->after($stored)->response($tooMany),
            ];

            $email = $request->input('email');

            if (is_string($email) && trim($email) !== '') {
                $limits[] = Limit::perHour(5)
                    ->by('email:'.$company.':'.hash('sha256', mb_strtolower(trim($email))))
                    ->after($stored)
                    ->response($tooMany);
            }

            return $limits;
        });
    }

    /**
     * Named limiters of the customer profile. Each has its own counter; an unprefixed
     * `throttle:N,M` shares one per user with every other such route, so a few catalogue page
     * views used to block the data download (and the download then blocked the catalogue).
     *
     * All of them count in `after()`, so only the outcome named there is spent. The price:
     * requests running in parallel are all checked before any of them is counted.
     */
    private function registerProfileRateLimiters(): void
    {
        // Data download: only a file that was really delivered counts.
        RateLimiter::for('profile-data-export', function (Request $request) {
            return Limit::perHour(3)
                ->by($request->user()?->id ?: $request->ip())
                ->after(fn ($response) => $response->getStatusCode() === 200)
                ->response(function (Request $request, array $headers) {
                    $message = __('account.data_export.limit_reached');

                    if ($request->expectsJson()) {
                        return response()->json(['message' => $message], 429, $headers);
                    }

                    return redirect()->route('profile.security')->with('error', $message);
                });
        });

        // Email change sends mail to an address the sender types. Only requests that sent it
        // count (ProfileController::requestEmailChange() marks them).
        RateLimiter::for('profile-email-change', function (Request $request) {
            $email = $request->input('email');
            $target = hash('sha256', mb_strtolower(trim(is_string($email) ? $email : '')));

            $limits = [
                Limit::perHour(3)->by('user:'.($request->user()?->id ?: $request->ip())),
                Limit::perHour(3)->by('target:'.$target),
                Limit::perHour(20)->by('ip:'.$request->ip()),
            ];

            foreach ($limits as $limit) {
                $limit->after(fn () => $request->attributes->get('profile_email_change_mail_sent') === true)
                    ->response(fn (Request $request, array $headers) => $this->profileFormThrottled(
                        $request, $headers, 'changeEmail', 'email', __('account.email_change.limit_reached')
                    ));
            }

            return $limits;
        });

        // Account deletion mails. Only requests that sent one count
        // (ProfileController::requestDeletion() marks them).
        RateLimiter::for('profile-deletion-mail', function (Request $request) {
            return Limit::perHour(3)
                ->by($request->user()?->id ?: $request->ip())
                ->after(fn () => $request->attributes->get('profile_deletion_mail_sent') === true)
                ->response(fn (Request $request, array $headers) => $this->profileFormThrottled(
                    $request, $headers, 'deleteAccount', 'password', __('account.deletion.limit_reached')
                ));
        });

        // One budget of wrong current passwords for the three forms that ask for it.
        RateLimiter::for('profile-password-check', function (Request $request) {
            return Limit::perMinutes(15, 10)
                ->by($request->user()?->id ?: $request->ip())
                ->after(fn () => $request->attributes->get('profile_password_check_failed') === true)
                ->response(function (Request $request, array $headers) {
                    [$bag, $field] = match ($request->route()?->getName()) {
                        'profile.password.update' => ['changePassword', 'current_password'],
                        'profile.delete.request' => ['deleteAccount', 'password'],
                        default => ['changeEmail', 'password'],
                    };

                    return $this->profileFormThrottled($request, $headers, $bag, $field, __('account.password_check.limit_reached'));
                });
        });
    }

    /**
     * Over the limit on a profile form: back to the form, with the message in its own error bag.
     *
     * @param  array<string, mixed>  $headers
     */
    private function profileFormThrottled(Request $request, array $headers, string $bag, string $field, string $message): \Symfony\Component\HttpFoundation\Response
    {
        if ($request->expectsJson()) {
            // Retry-After only: the X-RateLimit headers would tell which limit was hit.
            return response()->json(['message' => $message], 429, Arr::only($headers, 'Retry-After'));
        }

        return redirect()->route('profile.security')
            ->withInput($request->only('email'))
            ->withErrors([$field => $message], $bag);
    }

    /**
     * Close the cross-tenant leak on POST /livewire/update (Livewire's own shared
     * AJAX endpoint, registered with only the base 'web' middleware — it never runs
     * ResolveTenant/RequireTenant, so almost all real /admin interaction (table
     * loads, filters, form saves) resolved the tenant from `session('tenant_id')`
     * alone, which ResolveTenant overwrites on ANY successful subdomain visit by
     * the same browser (even an unrelated tab, even anonymous) — a poisoned
     * session let a staff/admin user with an open Org A admin tab silently read
     * and write Org B's data via ordinary Livewire interactions.
     *
     * Fix uses Livewire 3's own `PersistentMiddleware` mechanism (already shipped
     * for exactly this class of problem — Sanctum/Jetstream auth middleware are
     * in its default allow-list). Every Livewire component's snapshot carries a
     * tamper-proof `memo.path`/`memo.method` — the URL that ORIGINALLY mounted it
     * (set at full-page-load time, verified by Livewire's own checksum before our
     * code ever sees it). On every subsequent /livewire/update call, Livewire
     * builds a fake request with that original path/method (but the REAL,
     * current request's Host header, cookies and session) and replays whichever
     * of the *matched route's* middleware are in this allow-list.
     *
     * Adding ResolveTenant + RequireTenant here means:
     * - A component mounted under /admin/* replays ResolveTenant against the
     *   REAL Host header of the tab making the AJAX call (never the stale
     *   session), re-deriving the correct tenant and re-running the
     *   canAccessTenant() staff-authorization check — then OVERWRITES
     *   session('tenant_id') with the correct value before Filament resolves
     *   any BelongsToOrganization-scoped query for this update.
     * - A component mounted under /platform/* never matches a route carrying
     *   these two middleware (PlatformPanelProvider never registers them), so
     *   the replay is a no-op — platform Livewire traffic is completely
     *   unaffected, exactly as today.
     *
     * See the doc above for the full design/rationale, rejected alternatives,
     * and residual limitations.
     *
     * UPDATE (fix/tenant-scoped-route-binding, ClickUp 123k99ct3j6): the base
     * 'web' middleware group now ALSO carries ResolveTenant (bootstrap/app.php —
     * fixing route-model-binding running before tenant resolution). That means
     * the OUTER /livewire/update request itself now re-resolves the tenant from
     * ITS OWN real Host header before Livewire even dispatches to a component —
     * this replay mechanism is no longer the only thing standing between a
     * stale session and a cross-tenant read on that endpoint. Kept as-is
     * anyway: RequireTenant is still NOT in the base group (root-domain routes
     * need the "no tenant" branch to reach them), and this replay is what
     * enforces RequireTenant's 404 for a component whose *mount* URL demands a
     * tenant. Removing this would still be a regression.
     *
     * UPDATE (VULN-003 Layer 8, 2026-08-31): TenantFeature::currentTenant() no
     * longer reads session('tenant_id') on any REAL request — that fallback
     * branch (the thing this whole fix was originally protecting against) is
     * gone from production and from any genuine HTTP request in tests alike.
     * A narrow escape hatch remains, but ONLY for Livewire::test()-driven
     * component tests that never dispatch through the HTTP kernel at all
     * (APP_ENV=testing AND ResolveTenant never ran for the request — see
     * TenantFeature::currentTenant()'s own guard) — a real /livewire/update
     * request, in production or in an HTTP-driven test, never qualifies. The
     * "OVERWRITES session('tenant_id')" line above is therefore incidental,
     * not load-bearing, for any real request: it's the OUTER request's
     * `tenant` ATTRIBUTE — set directly from the real Host header by the
     * base-group ResolveTenant call the previous UPDATE describes — that
     * BelongsToOrganization's scope and `creating` hook actually read. This
     * replay's own middleware execution is still load-bearing for a different
     * reason: RequireTenant's 404 abort (fatal, propagates out of the whole
     * update) is still the only thing that stops an update whose *mount* URL
     * demands a tenant from continuing when none can be resolved — see
     * app/docs/security/patterns/livewire-tenant-isolation.md, updated
     * "Guarantees" section.
     */
    private function registerLivewireTenantIsolation(): void
    {
        \Livewire\Livewire::addPersistentMiddleware([
            \App\Http\Middleware\ResolveTenant::class,
            \App\Http\Middleware\RequireTenant::class,
        ]);
    }

    /**
     * Share global feature flags with all Blade views.
     *
     * Provides $bookingEnabled, $rentalEnabled, $registrationEnabled, $contactPhone,
     * $contactEmail for conditional rendering of CTAs, cart links, and registration
     * links.
     */
    private function shareFeatureFlags(): void
    {
        view()->composer('*', function ($view) {
            $sm = app(SettingsManager::class);
            $view->with('bookingEnabled', $sm->isBookingEnabled());
            $view->with('rentalEnabled', $sm->isRentalEnabled());
            $view->with('registrationEnabled', $sm->isRegistrationEnabled());
            $view->with('contactPhone', $sm->get('contact.phone', ''));
            // Used on the root domain (no tenant resolved) as the fallback
            // call-to-action where a "sign up" link used to be -- there is no
            // public self-serve registration anymore, see routes/web.php.
            $view->with('contactEmail', $sm->contactInformation()['email'] ?? 'kontakt@registro.app');
        });
    }

    /**
     * Share brand design variables with mail views.
     *
     * Injects $brandColor, $brandName, and $logoUrl into vendor mail templates
     * so transactional emails can use tenant brand color and logo.
     *
     * Only injects values when the tenant has email branding enabled.
     * Skipped in testing environment to avoid DB hits during mail tests.
     */
    private function shareMailBrandVariables(): void
    {
        if ($this->app->environment('testing')) {
            return;
        }

        view()->composer('vendor.mail.*', function ($view) {
            try {
                $sm = app(SettingsManager::class);

                $brandColor = $sm->useColorInEmails() ? $sm->brandColor() : null;
                $logoUrl = $sm->useLogoInEmails() ? $sm->headerLogo() : null;
                $brandName = $sm->brandName();

                $view->with('brandColor', $brandColor);
                $view->with('logoUrl', $logoUrl);
                $view->with('brandName', $brandName);
            } catch (\Throwable) {
                // Fail silently — mail must not be blocked by a settings error
            }
        });
    }

    /**
     * Override runtime mail configuration with settings from database.
     *
     * This allows dynamic SMTP configuration without modifying .env file.
     * Only applies if smtp_host is set in database settings.
     * Skipped in testing environment to prevent SMTP configuration.
     */
    private function configureMailFromDatabase(): void
    {
        // Skip in testing environment
        if ($this->app->environment('testing')) {
            return;
        }

        try {
            $settingsManager = app(SettingsManager::class);
            $emailSettings = $settingsManager->group('email');

            // Only override if SMTP host is configured
            if (! empty($emailSettings['smtp_host'])) {
                config([
                    'mail.mailers.smtp.host' => $emailSettings['smtp_host'],
                    'mail.mailers.smtp.port' => $emailSettings['smtp_port'] ?? 587,
                    'mail.mailers.smtp.encryption' => $emailSettings['smtp_encryption'] ?? 'tls',
                    'mail.mailers.smtp.username' => $emailSettings['smtp_username'] ?? null,
                    'mail.mailers.smtp.password' => $emailSettings['smtp_password'] ?? null,
                    'mail.from.address' => $emailSettings['from_address'] ?? config('mail.from.address'),
                    'mail.from.name' => $emailSettings['from_name'] ?? config('mail.from.name'),
                ]);
            }
        } catch (\Exception $e) {
            // Fail silently during migrations or if settings table doesn't exist yet
            // This prevents errors during initial setup
        }
    }

    /**
     * The address of whoever runs this installation, '' when none is set. Never found by role:
     * the operator need not have an account here.
     *
     * Falls back to the closure-request address so a fresh install is not silently unmonitored.
     */
    private function operatorEmail(): string
    {
        foreach (['platform.new_tenant_notification_email', 'account.closure_request_email'] as $setting) {
            $email = app(SettingsManager::class)->getGlobal($setting);

            if (is_string($email) && trim($email) !== '') {
                return trim($email);
            }
        }

        return '';
    }

    /**
     * The password is already changed when this runs, so a mail that cannot be queued is
     * reported and must not turn the finished reset into an error page.
     */
    private function announceSuperAdminPasswordReset(User $user): void
    {
        $recipients = collect([$user->email, $this->operatorEmail()])
            ->filter()
            ->unique(fn (string $email): string => mb_strtolower($email));

        foreach ($recipients as $email) {
            // Each on its own: one address that fails must not cost the other its message.
            rescue(fn () => Notification::route(EmailServiceChannel::class, $email)->notify(
                SuperAdminPasswordResetNotification::for(
                    $user,
                    ipAddress: (string) request()->ip(),
                    resetUrl: TenantUrl::route(null, 'password.request'),
                )
            ));
        }
    }

    /**
     * Register event listeners for email notifications.
     *
     * Maps domain events to notification dispatchers.
     */
    private function registerEventListeners(): void
    {
        // User Registration (end CUSTOMER creating an account on a tenant's site)
        Event::listen(UserRegistered::class, function (UserRegistered $event) {
            $event->user->notify(new UserRegisteredNotification($event->user, $event->organization));
        });

        // Tenant Registration (a BUSINESS signing up for this installation).
        //
        // Two recipients, deliberately: the owner needs their panel address --
        // without it, closing the browser loses the only route back -- and the
        // operator needs to know a tenant appeared at all, since nothing else
        // tells them.
        Event::listen(TenantRegistered::class, function (TenantRegistered $event) {
            $event->owner->notify(new TenantWelcomeNotification($event->organization));

            $operatorEmail = $this->operatorEmail();

            if ($operatorEmail !== '') {
                Notification::route(EmailServiceChannel::class, $operatorEmail)
                    ->notify(new NewTenantRegisteredNotification($event->organization, $event->owner));
            }
        });

        // Password Reset
        //
        // This listener is synchronous, so it still runs inside the request that
        // asked for the reset — the ONLY place where the tenant and the request
        // host are resolvable. Both values are computed here and handed to the
        // notification, which is queued and must never look them up itself:
        //
        //   - route(..., absolute: true) is correct here because ResolveTenant
        //     has already called URL::forceRootUrl() for this host. On a worker
        //     the same call falls back to APP_URL — the ROOT domain on today's
        //     shared stack, where /admin/login is a 404 (measured).
        //   - appName() resolves through TenantFeature::currentTenant(), which is
        //     null on a worker, so reading it there would put the platform's name
        //     in a whitelabel tenant's e-mail.
        Event::listen(PasswordResetRequested::class, function (PasswordResetRequested $event) {
            $link = ['token' => $event->token, 'email' => $event->user->email];

            $event->user->notify(new PasswordResetNotification(
                user: $event->user,
                token: $event->token,
                // A super-admin sets the password on the platform's address, also when
                // the reset was asked for on a company's site.
                resetUrl: $event->user->hasRole('super-admin') && request()->attributes->has('tenant')
                    ? TenantUrl::route(null, 'password.reset', $link)
                    : route('password.reset', $link, absolute: true),
                appName: app(SettingsManager::class)->appName(),
                expiresInMinutes: (int) config('auth.passwords.users.expire', 60),
            ));
        });

        // A super-admin's password was reset: the account and the operator are told.
        Event::listen(PasswordReset::class, function (PasswordReset $event) {
            if ($event->user instanceof User && $event->user->hasRole('super-admin')) {
                rescue(fn () => $this->announceSuperAdminPasswordReset($event->user));
            }
        });

        // Admin Created User (password setup email)
        Event::listen(AdminCreatedUser::class, function (AdminCreatedUser $event) {
            $event->user->notify(new AdminCreatedUserNotification($event->user, $event->organization));
        });

        // Appointment Created
        Event::listen(AppointmentCreated::class, function (AppointmentCreated $event) {
            // Notify customer
            $event->appointment->customer->notify(
                new AppointmentCreatedNotification($event->appointment, 'customer')
            );
        });

        // Appointment Rescheduled
        Event::listen(AppointmentRescheduled::class, function (AppointmentRescheduled $event) {
            $event->appointment->customer->notify(
                new AppointmentRescheduledNotification(
                    $event->appointment,
                    $event->oldDate,
                    $event->newDate,
                    'staff'
                )
            );
        });

        // Appointment Cancelled
        Event::listen(AppointmentCancelled::class, function (AppointmentCancelled $event) {
            $event->appointment->customer->notify(
                new AppointmentCancelledNotification($event->appointment, $event->reason)
            );
        });

        // ========== ORDER NOTIFICATIONS ==========

        // Order Accepted Offline: notify customer + admin/org owner (order is
        // reserved, NOT paid yet — staff records the actual payment later via
        // OrderService::recordOfflinePayment(), which fires OrderPaid itself).
        // ClickUp 123k99cvc55: before this, the owner had no email for this
        // path at all — only OrderPaid notified them.
        Event::listen(OrderAcceptedOffline::class, function (OrderAcceptedOffline $event) {
            $order = $event->order->load(['user', 'organization.owner']);

            if ($order->user) {
                $order->user->notify(new OrderAcceptedOfflineNotification($order, 'customer'));
            } else {
                \Log::warning('OrderAcceptedOffline: no user attached, skipping customer notification', [
                    'order_id' => $order->id,
                ]);
            }

            if ($order->organization?->owner) {
                $order->organization->owner->notify(new OrderAcceptedOfflineNotification($order, 'admin'));
            }
        });

        // Order Paid: notify customer + admin/org owner
        Event::listen(OrderPaid::class, function (OrderPaid $event) {
            $order = $event->order->load(['user', 'organization.owner']);

            if ($order->user) {
                $order->user->notify(new OrderPaidNotification($order, 'customer'));
            } else {
                \Log::warning('OrderPaid: no user attached, skipping customer notification', [
                    'order_id' => $order->id,
                ]);
            }

            // The admin message says "new order, sign in to confirm it". An order the company has
            // already confirmed (pay at pickup, payment recorded later) needs neither.
            if ($order->organization?->owner && $order->status !== 'confirmed') {
                $order->organization->owner->notify(new OrderPaidNotification($order, 'admin'));
            }
        });

        // Order Confirmed: notify customer
        Event::listen(OrderConfirmed::class, function (OrderConfirmed $event) {
            $order = $event->order->load('user');

            if ($order->user) {
                $order->user->notify(new OrderConfirmedNotification($order));
            } else {
                \Log::warning('OrderConfirmed: no user attached, skipping customer notification', [
                    'order_id' => $order->id,
                ]);
            }
        });

        // Order Cancelled: notify customer, and the company when it was not its own
        // decision (unless this was an internal
        // compensation cancel, e.g. P24 registration failure right after
        // checkout — see OrderService::cancel($order, $reason, notify: false))
        Event::listen(OrderCancelled::class, function (OrderCancelled $event) {
            if (! $event->notify) {
                \Log::info('OrderCancelled: notify=false, skipping notifications (internal compensation)', [
                    'order_id' => $event->order->id,
                ]);

                return;
            }

            $order = $event->order->load(['user', 'organization.owner']);

            if ($order->user) {
                $order->user->notify(new OrderCancelledNotification($order, $event->reason, $event->messageForCustomer));
            } else {
                \Log::warning('OrderCancelled: no user attached, skipping customer notification', [
                    'order_id' => $order->id,
                ]);
            }

            if ($order->organization?->owner && $event->reason->isNewsToTheCompany()) {
                $order->organization->owner->notify(new AdminOrderCancelledNotification($order, $event->reason));
            }
        });

        // Order Handed Over: notify customer ("Wydano klientowi" admin action)
        Event::listen(OrderHandedOver::class, function (OrderHandedOver $event) {
            $order = $event->order->load('user');

            if ($order->user) {
                $order->user->notify(new OrderHandedOverNotification($order));
            } else {
                \Log::warning('OrderHandedOver: no user attached, skipping customer notification', [
                    'order_id' => $order->id,
                ]);
            }
        });

        // Order Returned: notify customer ("Sprzęt zwrócony" admin action)
        Event::listen(OrderReturned::class, function (OrderReturned $event) {
            $order = $event->order->load('user');

            if ($order->user) {
                $order->user->notify(new OrderReturnedNotification($order));
            } else {
                \Log::warning('OrderReturned: no user attached, skipping customer notification', [
                    'order_id' => $order->id,
                ]);
            }
        });

        // Order Paid: record analytics
        Event::listen(OrderPaid::class, RecordAnalyticsOnOrderPaid::class);

        // ========== RENTAL NOTIFICATIONS ==========

        // Rental Cancelled: notify customer
        Event::listen(RentalCancelled::class, SendRentalCancelledNotification::class);

        // ========== SECURITY: SESSION REGENERATION ==========

        // Force session regeneration on EVERY login (prevents session fixation attacks)
        Event::listen(Login::class, function (Login $event) {
            request()->session()->regenerate();
            \Log::info('Session regenerated after login', [
                'user' => $event->user->email,
                'guard' => $event->guard,
                'ip' => request()->ip(),
            ]);
        });

        // ========== SMS NOTIFICATIONS ==========

        // Send booking confirmation SMS when customer creates appointment
        Event::listen(AppointmentCreated::class, function (AppointmentCreated $event) {
            $this->sendSmsNotification(
                TemplateKey::APPOINTMENT_CREATED->value,
                $event->appointment,
                'send_booking_confirmation'
            );
        });

        // Send admin confirmation SMS when admin confirms appointment
        Event::listen(AppointmentConfirmed::class, function (AppointmentConfirmed $event) {
            $this->sendSmsNotification(
                TemplateKey::APPOINTMENT_CONFIRMED->value,
                $event->appointment,
                'send_admin_confirmation'
            );
        });

        // Send cancellation SMS when appointment is cancelled
        Event::listen(AppointmentCancelled::class, function (AppointmentCancelled $event) {
            $this->sendSmsNotification(
                TemplateKey::APPOINTMENT_CANCELLED->value,
                $event->appointment,
                'send_cancellation' // Will use default true if not set
            );
        });

        // Send rescheduled SMS when appointment is rescheduled
        Event::listen(AppointmentRescheduled::class, function (AppointmentRescheduled $event) {
            $this->sendSmsNotification(
                TemplateKey::APPOINTMENT_RESCHEDULED->value,
                $event->appointment,
                'send_rescheduled' // Will use default true if not set
            );
        });
    }

    /**
     * Send SMS notification for appointment event.
     *
     * @param  string  $templateKey  Template key (e.g., 'appointment-created')
     * @param  \App\Models\Appointment  $appointment  The appointment
     * @param  string  $settingKey  Setting key to check if enabled (e.g., 'send_booking_confirmation')
     */
    private function sendSmsNotification(string $templateKey, $appointment, string $settingKey): void
    {
        try {
            $smsService = app(SmsService::class);
            $settingsManager = app(SettingsManager::class);
            $smsSettings = $settingsManager->group('sms');

            // Check if SMS globally enabled
            if (! ($smsSettings['enabled'] ?? SettingsManager::DEFAULTS['sms.enabled'])) {
                return;
            }

            // Check if specific notification type is enabled
            if (! ($smsSettings[$settingKey] ?? SettingsManager::DEFAULTS["sms.{$settingKey}"] ?? true)) {
                return;
            }

            // Get phone number - prefer appointment.phone (captured at booking time)
            // Fall back to customer.phone if appointment doesn't have one
            $customerPhone = $appointment->phone ?? $appointment->customer?->phone ?? null;
            if (! $customerPhone) {
                \Log::warning('Cannot send SMS notification: no phone number available', [
                    'appointment_id' => $appointment->id,
                    'template_key' => $templateKey,
                ]);

                return;
            }

            // Get customer name - prefer appointment fields (captured at booking time)
            $customerName = trim(($appointment->first_name ?? '').' '.($appointment->last_name ?? ''));
            if (empty($customerName)) {
                $customerName = $appointment->customer?->name ?? 'Klient';
            }

            // Get customer preferred language
            $language = $appointment->customer?->preferred_language ?? 'pl';

            // Prepare template data
            $data = [
                'customer_name' => $customerName,
                'service_name' => $appointment->service?->name ?? 'N/A',
                'appointment_date' => $appointment->appointment_date->format('Y-m-d'),
                'appointment_time' => $appointment->start_time->format('H:i'),
                'location_address' => $appointment->location_address ?? 'N/A',
                'app_name' => $settingsManager->appName(),
                'contact_phone' => $settingsManager->get('contact.phone', ''),
            ];

            // Send SMS
            $smsService->sendFromTemplate(
                $templateKey,
                $language,
                $customerPhone,
                $data,
                ['appointment_id' => $appointment->id]
            );

            \Log::info('SMS notification sent successfully', [
                'template_key' => $templateKey,
                'appointment_id' => $appointment->id,
                'phone' => substr($customerPhone, 0, 3).'***', // Masked for privacy
            ]);
        } catch (\Exception $e) {
            // Log error but don't throw - SMS failure shouldn't block appointment flow
            \Log::error('Failed to send SMS notification', [
                'template_key' => $templateKey,
                'appointment_id' => $appointment->id ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
