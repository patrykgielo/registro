<?php

use App\Http\Controllers\Api\SmsApiIncomingController;
use App\Http\Controllers\Api\SmsApiWebhookController;
use App\Http\Controllers\Api\VehicleDataController;
use App\Http\Controllers\AppointmentController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\Dev\FakePaymentController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderProtocolController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\PortfolioController;
use App\Http\Controllers\PostController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PromotionController;
use App\Http\Controllers\RentalBookingController;
use App\Http\Controllers\RentalController;
use App\Http\Controllers\RentalExtensionController;
use App\Http\Controllers\ServiceController;
use App\Http\Controllers\UserAddressController;
use App\Http\Controllers\UserVehicleController;
use App\Http\Controllers\WebhookController;
use App\Http\Middleware\CheckBookingEnabled;
use App\Http\Middleware\CheckRegistrationEnabled;
use App\Http\Middleware\CheckRentalEnabled;
use App\Http\Middleware\RequireTenant;
use App\Http\Middleware\ResolveTenant;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

// Public home route — deliberate exception to the RequireTenant pattern below.
// On the root domain (no subdomain) ResolveTenant sets no `tenant` attribute by
// design ("marketplace, no tenant context"). RequireTenant would hard-404 that,
// but this route already has graceful no-page fallbacks (home-fallback view) for
// exactly this case. Do NOT add RequireTenant::class back here.
//
// IMPORTANT: gate on the `tenant` REQUEST ATTRIBUTE directly, not on
// SettingsManager::get()/Page::find() (which resolve "current tenant" via
// TenantFeature::currentTenant()). currentTenant() has a 3rd fallback branch
// reading session('tenant_id'), which ResolveTenant writes on EVERY subdomain
// visit — including anonymous ones. A visitor who merely browsed orgB's
// subdomain earlier in the same browser session and then hits the root
// domain would otherwise have orgB's own homepage setting/page resolved and
// rendered on the root domain (VULN-003 Layer 1/2 gap). There is no
// legitimate "global marketplace homepage" built yet, so on a true root-
// domain request (no tenant attribute) we skip the tenant-aware lookup
// entirely and always render home-fallback.
Route::middleware([ResolveTenant::class])->get('/', function (\Illuminate\Http\Request $request) {
    if (! $request->attributes->get('tenant')) {
        return view('home-fallback');
    }

    $settingsManager = app(\App\Support\Settings\SettingsManager::class);
    $pageId = $settingsManager->get('cms.homepage_page_id');

    if (! $pageId) {
        return view('home-fallback');
    }

    $page = \App\Models\Page::find($pageId);

    if (! $page || ! $page->isPublished()) {
        return view('home-fallback');
    }

    return view('pages.show', [
        'page' => $page,
        'layout' => $page->layout,
        ...\App\Support\Seo\MetaTagBuilder::forModel($page),
    ]);
})->name('home');

// Health check endpoint (for CI/CD deployment verification)
Route::get('/health', function () {
    try {
        // Check database connection
        DB::connection()->getPdo();

        // Check Redis connection
        Cache::store('redis')->get('health-check-probe');

        // Check critical services
        $checks = [
            'database' => DB::connection()->getPdo() !== null,
            'redis' => Cache::store('redis')->connection()->ping(),
        ];

        $allHealthy = collect($checks)->every(fn ($status) => $status === true || $status === 'PONG');

        return response()->json([
            'status' => $allHealthy ? 'healthy' : 'degraded',
            'checks' => $checks,
            'timestamp' => now()->toIso8601String(),
            'version' => config('app.version', 'unknown'),
        ], $allHealthy ? 200 : 503);
    } catch (\Exception $e) {
        return response()->json([
            'status' => 'unhealthy',
            'error' => $e->getMessage(),
            'timestamp' => now()->toIso8601String(),
        ], 500);
    }
})->name('health');

// CMS Content routes - Posts, Promotions, Portfolio (with prefixes)
// ResolveTenant needed for BelongsToOrganization scope on content models
Route::middleware([ResolveTenant::class, RequireTenant::class])->group(function () {
    Route::get('/aktualnosci/kategoria/{category:slug}', [PostController::class, 'category'])->name('post.category');
    Route::get('/aktualnosci/{slug}', [PostController::class, 'show'])->name('post.show');
    Route::get('/promocje/{slug}', [PromotionController::class, 'show'])->name('promotion.show');
    Route::get('/portfolio/kategoria/{category:slug}', [PortfolioController::class, 'category'])->name('portfolio.category');
    Route::get('/portfolio/{slug}', [PortfolioController::class, 'show'])->name('portfolio.show');
});

// Legacy redirect: /strona/{slug} -> /{slug} (SEO 301 permanent redirect)
Route::get('/strona/{slug}', function (string $slug) {
    return redirect()->route('page.show', $slug, 301);
})->name('page.legacy');

// Sitemap (per-tenant) — queries tenant-owned content models (Page/Post/PortfolioItem/Service),
// MUST carry RequireTenant (VULN-003) right after ResolveTenant, same as every other content route.
Route::middleware([ResolveTenant::class, RequireTenant::class])
    ->get('/sitemap.xml', \App\Http\Controllers\SitemapController::class)
    ->name('sitemap');

// Service Pages routes (P0: SEO-friendly Polish URLs with rate limiting)
Route::middleware([ResolveTenant::class, RequireTenant::class, 'throttle:60,1,services'])->group(function () {
    Route::get('/uslugi', [ServiceController::class, 'index'])->name('services.index');
    Route::get('/uslugi/{service:slug}', [ServiceController::class, 'show'])->name('service.show');
});

// Service inquiry (price-on-request contact form). Named limiter: AppServiceProvider.
// Every positional throttle in this file needs a third argument (its own counter) - without it
// all of them count into one (ThrottleCountersTest).
Route::post('/uslugi/{service:slug}/zapytaj', [\App\Http\Controllers\ServiceInquiryController::class, 'store'])
    ->middleware([ResolveTenant::class, RequireTenant::class, 'throttle:service-inquiry'])
    ->name('service.inquiry');

// The "inquiry_form" page block: no product in the address. Same limiter, so two forms share one limit.
Route::post('/zapytanie', [\App\Http\Controllers\InquiryController::class, 'store'])
    ->middleware([ResolveTenant::class, RequireTenant::class, 'throttle:service-inquiry'])
    ->name('inquiry.store');

// Rental Catalogue routes (public, tenant-scoped)
Route::middleware([ResolveTenant::class, RequireTenant::class, 'throttle:60,1,rental-catalogue'])->group(function () {
    Route::get('/wypozyczalnia', [RentalController::class, 'index'])->name('rental.index');
    Route::get('/wypozyczalnia/{category:slug}', [RentalController::class, 'showCategory'])->name('rental.category');

    // Rental product pages (offer phase 3). ORDER MATTERS: the literal `produkt` segment (a product
    // WITHOUT a category) must be registered before `{category}/{service}`, or "produkt" would be read
    // as a category slug - which is also why that slug is reserved (RentalCategory::RESERVED_SLUG).
    // The two-parameter route binds `{service:slug}` THROUGH `RentalCategory::services()` (scoped
    // bindings, inferred from the plural parameter name): a product under the wrong category, or a
    // time-slot service, is a 404 - one canonical address, no redirects.
    Route::get('/wypozyczalnia/produkt/{service:slug}', [ServiceController::class, 'showUncategorisedRentalProduct'])
        ->name('rental.product.uncategorised');
    Route::get('/wypozyczalnia/{category:slug}/{service:slug}', [ServiceController::class, 'showRentalProduct'])
        ->scopeBindings()
        ->name('rental.product');
});

// Rental availability AJAX endpoints (read-only, higher rate limit)
Route::middleware([ResolveTenant::class, RequireTenant::class, 'throttle:60,1,rental-availability'])->name('rental.')->group(function () {
    Route::get('/api/rental/{service:slug}/dostepnosc', [RentalBookingController::class, 'checkAvailability'])
        ->name('availability');
    Route::get('/api/rental/{service:slug}/kalendarz', [RentalBookingController::class, 'monthlyAvailability'])
        ->name('calendar');
});

// Location switcher (Faza 5.2, 86cbahqg8) — deliberately public, no 'auth':
// LocationContext is session-based, not tied to a logged-in user, and the
// header switcher this serves is visible to guests too.
Route::post('/lokalizacja/wybierz', [\App\Http\Controllers\LocationSelectionController::class, 'store'])
    ->middleware([ResolveTenant::class, RequireTenant::class, 'throttle:30,1,location-select'])
    ->name('location.select');

// Cart & Checkout routes (Sprint 2+ — new e-commerce flow, requires auth + tenant)
// RequireTenant right after ResolveTenant (VULN-003 Layer 4) — abort_unless($org !== null)
// alone in Cart/Checkout/OrderController is not enough: TenantFeature::currentTenant()'s
// session fallback resolves a stale tenant on the root domain even without RequireTenant.
Route::middleware([ResolveTenant::class, RequireTenant::class, 'auth', CheckRentalEnabled::class])->group(function () {
    Route::get('/koszyk', [CartController::class, 'show'])->name('cart.show');
    Route::post('/koszyk/dodaj', [CartController::class, 'add'])->name('cart.add');
    Route::delete('/koszyk/usun/{item}', [CartController::class, 'remove'])->name('cart.remove');
    Route::patch('/koszyk/ilosc/{item}', [CartController::class, 'updateQuantity'])->name('cart.update');
    Route::get('/koszyk/zamowienie', [CheckoutController::class, 'show'])->name('checkout.show');
    // "checkout-submit" (named limiter, AppServiceProvider::boot()) only counts
    // attempts that actually created an Order — a failed-validation resubmit on
    // this long, multi-field form (PESEL/NIP/REGON, business address, three
    // consents) does not spend the same budget as a real order.
    Route::post('/koszyk/zamowienie', [CheckoutController::class, 'submit'])
        ->middleware('throttle:checkout-submit')
        ->name('checkout.submit');
    Route::get('/koszyk/powrot', [CheckoutController::class, 'return'])->name('checkout.return');
    Route::get('/moje-zamowienia', [OrderController::class, 'index'])->name('orders.index');
    Route::get('/moje-zamowienia/{order}', [OrderController::class, 'show'])->name('orders.show');
    Route::post('/moje-zamowienia/{order}/anuluj', [OrderController::class, 'cancel'])->name('orders.cancel');
    Route::get('/moje-zamowienia/{order}/protokol-wydania', [OrderProtocolController::class, 'handover'])
        ->name('orders.protocol.handover');
    Route::get('/moje-zamowienia/{order}/protokol-zwrotu', [OrderProtocolController::class, 'returned'])
        ->name('orders.protocol.return');

    // Rental extension requests
    Route::get('/api/zamowienia/{order}/pozycje/{orderItem}/sprawdz-przedluzenie', [RentalExtensionController::class, 'checkAvailability'])
        ->name('orders.extension.check')
        ->middleware('throttle:20,1,rental-extension-check');
    Route::post('/moje-zamowienia/{order}/pozycje/{orderItem}/przedluz', [RentalExtensionController::class, 'store'])
        ->name('orders.extension.store')
        ->middleware('throttle:3,1,rental-extension-store');
});

// Przelewy24 webhook (no auth, no CSRF — excluded in bootstrap/app.php)
Route::post('/webhooks/przelewy24', [WebhookController::class, 'przelewy24'])
    ->middleware([ResolveTenant::class, 'throttle:60,1,p24-webhook'])
    ->name('webhooks.p24');

// Authentication routes (register disabled here, handled manually below with middleware)
// Wrapped in ResolveTenant so LoginController knows which tenant subdomain the user is on

// GET /login — no throttle (just rendering the form, no brute-force risk)
Route::get('/login', [\App\Http\Controllers\Auth\LoginController::class, 'showLoginForm'])
    ->middleware([ResolveTenant::class, 'guest'])
    ->name('login');

// POST /login — brute-force protection, own throttle bucket ("login" prefix).
// Illuminate\Foundation\Auth\ThrottlesLogins (pulled in by LoginController via
// AuthenticatesUsers) ALREADY throttles precisely — 5 FAILED attempts per
// email+IP per minute — and only counts failures, never successful logins or
// page views. This route-level limit is a coarser, IP-only backstop against
// tools that spray many different emails from one IP; it is not the primary
// brute-force defense and must never be removed together with ThrottlesLogins.
Route::post('/login', [\App\Http\Controllers\Auth\LoginController::class, 'login'])
    ->middleware([ResolveTenant::class, 'throttle:5,1,login']);

// Password reset / confirm routes — previously all shared ONE 5/min-per-IP
// bucket with POST /login (Laravel's default throttle key is domain+IP, not
// per-route-URI), so a routine "forgot password" flow — open the form, submit
// an email, then open the emailed link — burned 3 of that bucket's 5 slots on
// its own, on top of anything already spent on login attempts. A user doing
// nothing abnormal (two mistyped passwords, then a legitimate reset) could hit
// 429 before ever reaching the reset form. Split by what each route actually
// does: rendering a page carries no brute-force risk and gets no throttle at
// all (same reasoning as GET /login above); anything that checks a credential,
// validates a token, or sends mail to an attacker-controlled address gets its
// own dedicated bucket so it can neither be exhausted by, nor exhaust, login.
Route::middleware([ResolveTenant::class])->group(function () {
    Route::get('/password/reset', [\App\Http\Controllers\Auth\ForgotPasswordController::class, 'showLinkRequestForm'])
        ->name('password.request');
    Route::get('/password/reset/{token}', [\App\Http\Controllers\Auth\ResetPasswordController::class, 'showResetForm'])
        ->name('password.reset');
    Route::get('/password/confirm', [\App\Http\Controllers\Auth\ConfirmPasswordController::class, 'showConfirmForm'])
        ->name('password.confirm');

    // POST /logout — no brute-force surface (requires an existing authenticated
    // session via LoginController's own 'auth' middleware), so throttling it
    // defends nothing and only risks blocking legitimate multi-tab use.
    Route::post('/logout', [\App\Http\Controllers\Auth\LoginController::class, 'logout'])
        ->name('logout');
});

// POST /password/email — sends a reset link to an attacker-supplied address.
// Own bucket, stricter than login (3/min): the abuse here is inbox spam
// against a THIRD PARTY, not credential guessing against the requester's own
// account, so it warrants its own tighter ceiling regardless of login traffic.
// Laravel's password broker also enforces a 60s per-ACCOUNT cooldown
// (config('auth.passwords.users.throttle')) independently of this — that
// protects one target account from repeat mail, this route limit protects
// against spraying many different target addresses from a single IP.
Route::post('/password/email', [\App\Http\Controllers\Auth\ForgotPasswordController::class, 'sendResetLinkEmail'])
    ->middleware([ResolveTenant::class, 'throttle:3,1,password-email'])
    ->name('password.email');

// POST /password/reset — validates a reset token and sets a new password. Own
// bucket: this is the one endpoint where a leaked/guessed token could be
// brute-forced, so it keeps a dedicated limit independent of login/email.
Route::post('/password/reset', [\App\Http\Controllers\Auth\ResetPasswordController::class, 'reset'])
    ->middleware([ResolveTenant::class, 'throttle:5,1,password-reset'])
    ->name('password.update');

// POST /password/confirm — re-checks the ALREADY-authenticated user's own
// password before a sensitive action (ConfirmPasswordController requires
// 'auth' in its constructor). Own bucket so a burst of confirm attempts can't
// be starved by, or starve, unrelated login traffic from the same IP.
Route::post('/password/confirm', [\App\Http\Controllers\Auth\ConfirmPasswordController::class, 'confirm'])
    ->middleware([ResolveTenant::class, 'throttle:5,1,password-confirm']);

// Business registration used to live here: a public 2-step self-serve wizard
// (root domain only, `BusinessRegisterController`). Removed -- the model is
// now "we sign a contract and provision from the CLI"
// (`registro:tenant-provision`), and a public path that could mint a second
// Organization was one of only three ways a stack-per-tenant container's
// database could ever end up holding more than one. See
// app/docs/features/tenant-stack-provisioning.md.
//
// Every `route('register')` call site was audited and repointed or removed --
// see the removal notes in that doc. `register`, `register.step2.store`, and
// `/get-started` are intentionally gone; do not re-add without re-opening this
// decision.

// Customer registration (tenant subdomain: /register → single-step)
// ResolveTenant needed to attach user to organization on subdomain registration
Route::get('/customer/register', [RegisterController::class, 'showRegistrationForm'])
    ->middleware(['guest', ResolveTenant::class, CheckRegistrationEnabled::class])
    ->name('customer.register');
Route::post('/customer/register', [RegisterController::class, 'register'])
    ->middleware(['guest', ResolveTenant::class, CheckRegistrationEnabled::class]);

// Password Setup Routes (for admin-created users)
Route::get('/password/setup/{token}', [App\Http\Controllers\Auth\SetPasswordController::class, 'show'])
    ->name('password.setup');
Route::post('/password/setup', [App\Http\Controllers\Auth\SetPasswordController::class, 'store'])
    ->name('password.setup.store')
    ->middleware('throttle:6,1,password-setup'); // Rate limit: 6 attempts per minute

// Webhook routes (no authentication required, rate limited)
Route::prefix('api/webhooks')->name('webhooks.')->middleware('throttle:120,1,sms-webhooks')->group(function () {
    Route::post('/smsapi/delivery-status', [SmsApiWebhookController::class, 'handleDeliveryStatus'])
        ->name('smsapi.delivery-status');

    Route::post('/smsapi/incoming', [SmsApiIncomingController::class, 'handleIncoming'])
        ->name('smsapi.incoming');
});

// Protected routes (require authentication + tenant resolution)
// RequireTenant closes the VULN-003 session-fallback gap: booking/appointments/profile
// routes must hard-404 on the root domain even when a stale session tenant_id exists —
// see app/docs/security/vulnerabilities/VULN-003-root-domain-tenant-bypass.md (Layer 3).
Route::middleware(['auth', ResolveTenant::class, RequireTenant::class])->group(function () {
    // Booking routes - protected by CheckBookingEnabled middleware
    // When booking is disabled, these redirect to home page
    Route::middleware([CheckBookingEnabled::class])->group(function () {
        // Booking Wizard (new multi-step flow) + old single-page flow's view route —
        // VULN-001: view/AJAX-restore GET endpoints rate limited (60/min per user/IP)
        // to close the gap left by the original fix (only the POST endpoints were throttled).
        Route::middleware(['throttle:60,1,booking-pages'])->group(function () {
            Route::get('/services/{service}/book', [BookingController::class, 'create'])->name('booking.create');
            Route::get('/booking/step/{step}', [BookingController::class, 'showStep'])->name('booking.step');
            Route::get('/booking/change-service', [BookingController::class, 'changeService'])->name('booking.change-service');
            Route::get('/booking/restore-progress', [BookingController::class, 'restoreProgress'])->name('booking.restore-progress');
        });

        // Booking Wizard - Rate Limited POST endpoints
        Route::middleware(['throttle:30,1,booking-steps'])->group(function () {
            Route::post('/booking/step/{step}', [BookingController::class, 'storeStep'])->name('booking.step.store');
            Route::post('/booking/save-progress', [BookingController::class, 'saveProgress'])->name('booking.save-progress');
        });

        // Heavy-computation availability endpoints (AJAX) — VULN-001: stricter limit (20/min).
        // unavailable-dates scans 60 days across all staff for a service; available-slots
        // (old single-page flow) computes per-staff slot availability for a single day and
        // has the same-or-worse DoS profile (AppointmentService::getAvailableSlotsAcrossAllStaff()),
        // so it gets the same tier for consistency.
        Route::middleware(['throttle:20,1,booking-availability'])->group(function () {
            Route::get('/booking/unavailable-dates', [BookingController::class, 'getUnavailableDates'])
                ->name('booking.unavailable-dates');
            Route::get('/booking/available-slots', [BookingController::class, 'getAvailableSlots'])->name('booking.slots');
        });

        // Booking confirmation - Stricter rate limit (production only)
        $confirmThrottle = app()->environment('production') ? 'throttle:10,1,booking-confirm' : 'throttle:100,1,booking-confirm';
        Route::middleware([$confirmThrottle])->group(function () {
            Route::post('/booking/confirm', [BookingController::class, 'confirm'])->name('booking.confirm');
        });
    });

    // These booking routes stay accessible even when booking is disabled
    // (user may have just completed a booking before toggle was turned off)
    Route::get('/booking/confirmation', [BookingController::class, 'showConfirmation'])->name('booking.confirmation');
    Route::get('/booking/ical/{appointment}', [BookingController::class, 'downloadIcal'])->name('booking.ical');

    // Appointments
    Route::get('/my-appointments', [AppointmentController::class, 'index'])->name('appointments.index');
    Route::post('/appointments', [AppointmentController::class, 'store'])->name('appointments.store');
    Route::post('/appointments/{appointment}/cancel', [AppointmentController::class, 'cancel'])->name('appointments.cancel');

    // Profile routes
    Route::prefix('moje-konto')->name('profile.')->group(function () {
        // Profile index with grouped list navigation (iOS pattern)
        Route::get('/', [ProfileController::class, 'index'])->name('index');

        // Profile pages
        Route::get('/dane-osobowe', [ProfileController::class, 'personal'])->name('personal');
        Route::get('/pojazd', [ProfileController::class, 'vehicle'])->name('vehicle');
        Route::get('/adres', [ProfileController::class, 'address'])->name('address');
        Route::get('/powiadomienia', [ProfileController::class, 'notifications'])->name('notifications');
        Route::get('/bezpieczenstwo', [ProfileController::class, 'security'])->name('security');

        // Personal Info update
        Route::patch('/dane-osobowe', [ProfileController::class, 'updatePersonalInfo'])->name('personal.update');

        // Email Change
        Route::post('/email/zmien', [ProfileController::class, 'requestEmailChange'])->name('email.change')
            ->middleware(['throttle:profile-password-check', 'throttle:profile-email-change']);
        Route::get('/email/potwierdz/{token}', [ProfileController::class, 'confirmEmailChange'])->name('email.confirm');
        Route::post('/email/anuluj', [ProfileController::class, 'cancelEmailChange'])->name('email.cancel');

        // Password
        Route::patch('/haslo', [ProfileController::class, 'changePassword'])->name('password.update')
            ->middleware('throttle:profile-password-check');

        // Notifications update
        Route::patch('/powiadomienia/zapisz', [ProfileController::class, 'updateNotifications'])->name('notifications.update');

        // Vehicle (single)
        Route::post('/pojazd/zapisz', [UserVehicleController::class, 'store'])->name('vehicle.store');
        Route::patch('/pojazd/{vehicle}', [UserVehicleController::class, 'update'])->name('vehicle.update');
        Route::delete('/pojazd/{vehicle}', [UserVehicleController::class, 'destroy'])->name('vehicle.destroy');

        // Address (single)
        Route::post('/adres/zapisz', [UserAddressController::class, 'store'])->name('address.store');
        Route::patch('/adres/{address}', [UserAddressController::class, 'update'])->name('address.update');
        Route::delete('/adres/{address}', [UserAddressController::class, 'destroy'])->name('address.destroy');

        // Account Deletion
        Route::post('/usun-konto', [ProfileController::class, 'requestDeletion'])->name('delete.request')
            ->middleware(['throttle:profile-password-check', 'throttle:profile-deletion-mail']);
        // No GET deletes anything: mail scanners follow links. The link in the message moves the
        // token into the session, so the page with the button has none in its address.
        Route::get('/usun-konto/potwierdz/{token}', [ProfileController::class, 'openDeletionLink'])->name('delete.confirm');
        Route::get('/usun-konto/potwierdz', [ProfileController::class, 'showDeletionConfirmation'])->name('delete.review');
        Route::post('/usun-konto/potwierdz', [ProfileController::class, 'performDeletion'])->name('delete.perform');
        Route::post('/usun-konto/anuluj', [ProfileController::class, 'cancelDeletion'])->name('delete.cancel');

        // GDPR Data Export (Art. 20 - Right to data portability)
        Route::get('/eksport-danych', [ProfileController::class, 'exportData'])
            ->name('data.export')
            ->middleware('throttle:profile-data-export'); // 3 per hour, own counter
    });
});

Route::prefix('api')->name('api.')->middleware(['auth', ResolveTenant::class, 'throttle:60,1,vehicle-data'])->group(function () {
    Route::get('/vehicle-types', [VehicleDataController::class, 'vehicleTypes'])->name('vehicle-types');
    Route::get('/car-brands', [VehicleDataController::class, 'brands'])->name('car-brands');
    Route::get('/car-models', [VehicleDataController::class, 'models'])->name('car-models');
    Route::get('/vehicle-years', [VehicleDataController::class, 'years'])->name('vehicle-years');
});

// =============================================================================
// DEV ONLY — fake payment bypass (non-production environments)
// =============================================================================
if (! app()->isProduction()) {
    Route::post('/dev/fake-pay', [FakePaymentController::class, 'pay'])
        ->middleware(['auth', ResolveTenant::class, RequireTenant::class])
        ->name('dev.fake-pay');
}

// =============================================================================
// Platform — Organization Data Export (signed URL, Art. 28(3)(g) RODO)
// =============================================================================
// Accessible by: valid signed URL (7 days) OR authenticated super-admin (with the phone code).
// On the platform's own address only, like the panel.
// Authorization is handled in the controller — no auth middleware here,
// because the org owner may not have a Registro account / be logged in.
// Throttled: the signed URL streams a ZIP with full org PII.
//
// Gated on TENANT_SLUG like the rest of /platform: this is the one platform
// route defined here rather than by PlatformPanelProvider, so skipping that
// provider does not remove it. It carries no auth middleware by design, and a
// dedicated tenant stack has no super-admin and its own APP_KEY (so a signed URL
// minted elsewhere will not validate) — but an unauthenticated endpoint that
// streams full-PII exports has no reason to exist in a client's container.
// =============================================================================
if (! config('app.tenant_slug')) {
    Route::domain(config('app.domain'))->get('/platform/organizations/{organization}/data-export', [\App\Http\Controllers\Platform\OrganizationDataExportController::class, 'download'])
        ->name('platform.organization.data-export')
        ->middleware('throttle:10,1440,platform-data-export');
}

// =============================================================================
// CMS Pages - Catch-all Route (MUST BE LAST!)
// =============================================================================
// Pages are served at root level: /{slug} (WordPress-style SEO-friendly URLs)
// Example: /o-nas, /platformy-robocze, /regulamin-promocji
//
// This route MUST be defined LAST to prevent matching other routes.
// The constraint is still needed: packages may register their routes after this one.
// It rejects Page::SYSTEM_PATH_SEGMENTS as a first segment; the page form refuses those too, and more
// (Page::RESERVED_SLUGS).
// =============================================================================
Route::middleware([ResolveTenant::class, RequireTenant::class])->get('/{slug}', [PageController::class, 'show'])
    ->name('page.show')
    ->where('slug', \App\Models\Page::slugRoutePattern());
