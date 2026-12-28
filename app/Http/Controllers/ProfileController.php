<?php

namespace App\Http\Controllers;

use App\Http\Requests\Profile\ChangeEmailRequest;
use App\Http\Requests\Profile\ChangePasswordRequest;
use App\Http\Requests\Profile\RequestDeletionRequest;
use App\Http\Requests\Profile\UpdateNotificationsRequest;
use App\Http\Requests\Profile\UpdatePersonalInfoRequest;
use App\Models\AuditLog;
use App\Models\CarBrand;
use App\Models\User;
use App\Models\VehicleType;
use App\Notifications\DataExportCompletedNotification;
use App\Services\Gdpr\AccountDeletionService;
use App\Services\Gdpr\DataExportService;
use App\Services\ProfileService;
use App\Support\Settings\SettingsManager;
use App\Support\TenantFeature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class ProfileController extends Controller
{
    private const DELETION_TOKEN = 'account_deletion_token';

    public function __construct(
        protected ProfileService $profileService,
        protected SettingsManager $settings,
        protected AccountDeletionService $accountDeletion
    ) {}

    /**
     * Display profile index page with grouped list navigation.
     */
    public function index(Request $request): View
    {
        $user = $request->user();
        $user->load(['vehicles.vehicleType', 'vehicles.carBrand', 'vehicles.carModel', 'addresses']);

        // Get primary vehicle and address for display
        $vehicle = $user->vehicles()->first();
        $address = $user->addresses()->first();

        return view('profile.index', [
            'user' => $user,
            'vehicle' => $vehicle,
            'address' => $address,
        ]);
    }

    /**
     * Display personal info page.
     */
    public function personal(Request $request): View
    {
        return view('profile.pages.personal', [
            'user' => $request->user(),
        ]);
    }

    /**
     * Display vehicle page.
     */
    public function vehicle(Request $request): View
    {
        if (! TenantFeature::active('vehicles')) {
            abort(404);
        }

        $user = $request->user();
        $user->load(['vehicles.vehicleType', 'vehicles.carBrand', 'vehicles.carModel']);

        return view('profile.pages.vehicle', [
            'user' => $user,
            'vehicleTypes' => VehicleType::active()->ordered()->get(),
            'carBrands' => CarBrand::where('status', 'active')->orderBy('name')->get(),
        ]);
    }

    /**
     * Display address page.
     */
    public function address(Request $request): View
    {
        $user = $request->user();
        $user->load('addresses');

        return view('profile.pages.address', [
            'user' => $user,
            'googleMapsApiKey' => config('services.google_maps.api_key'),
            'googleMapsMapId' => $this->settings->get('map.map_id') ?? config('services.google_maps.map_id'),
        ]);
    }

    /**
     * Display notifications page.
     */
    public function notifications(Request $request): View
    {
        return view('profile.pages.notifications', [
            'user' => $request->user(),
        ]);
    }

    /**
     * Display security page.
     */
    public function security(Request $request): View
    {
        return view('profile.pages.security', [
            'user' => $request->user(),
            'deletion' => $this->accountDeletion->overview($request->user()),
        ]);
    }

    /**
     * Update personal information (name, phone).
     */
    public function updatePersonalInfo(UpdatePersonalInfoRequest $request): RedirectResponse
    {
        $this->profileService->updatePersonalInfo(
            $request->user(),
            $request->validated()
        );

        return redirect()->route('profile.personal')
            ->with('success', __('Dane osobowe zostały zaktualizowane.'));
    }

    /**
     * Request email change (start verification flow).
     */
    public function requestEmailChange(ChangeEmailRequest $request): RedirectResponse
    {
        $this->profileService->requestEmailChange(
            $request->user(),
            $request->validated('email')
        );

        // Read by the 'profile-email-change' limiter; request(), because the FormRequest is a copy.
        request()->attributes->set('profile_email_change_mail_sent', true);

        return redirect()->route('profile.security')
            ->with('success', __('Link weryfikacyjny został wysłany na nowy adres email.'));
    }

    /**
     * Confirm email change via token link.
     */
    public function confirmEmailChange(Request $request, string $token): RedirectResponse
    {
        $user = $request->user();

        if (! $user) {
            return redirect()->route('login')
                ->with('error', __('Musisz być zalogowany, aby zmienić email.'));
        }

        $success = $this->profileService->confirmEmailChange($user, $token);

        if ($success) {
            return redirect()->route('profile.security')
                ->with('success', __('Adres email został zmieniony.'));
        }

        return redirect()->route('profile.security')
            ->with('error', __('Link weryfikacyjny jest nieprawidłowy lub wygasł.'));
    }

    /**
     * Drop a pending email change.
     */
    public function cancelEmailChange(Request $request): RedirectResponse
    {
        $request->user()->cancelEmailChange();

        return redirect()->route('profile.security')
            ->with('success', __('account.email_change.cancelled'));
    }

    /**
     * Change password.
     */
    public function changePassword(ChangePasswordRequest $request): RedirectResponse
    {
        $this->profileService->changePassword(
            $request->user(),
            $request->validated('current_password'),
            $request->validated('password')
        );

        // The old "remember me" cookie is now void; give this browser a new one.
        $guard = Auth::guard('web');
        if ($request->cookies->has($guard->getRecallerName())) {
            $guard->login($request->user(), true);
        }

        return redirect()->route('profile.security')
            ->with('success', __('Hasło zostało zmienione.'));
    }

    /**
     * Update notification preferences.
     */
    public function updateNotifications(UpdateNotificationsRequest $request): RedirectResponse
    {
        $this->profileService->updateCommunicationPreferences(
            $request->user(),
            $request->validated(),
            $request->ip()
        );

        return redirect()->route('profile.notifications')
            ->with('success', __('Preferencje powiadomień zostały zaktualizowane.'));
    }

    /**
     * Request account deletion.
     */
    public function requestDeletion(RequestDeletionRequest $request): RedirectResponse
    {
        $outcome = $this->accountDeletion->request($request->user());

        if ($outcome !== AccountDeletionService::SENT) {
            return $this->deletionRefused($outcome);
        }

        // Read by the 'profile-deletion-mail' limiter; request(), because the FormRequest is a copy.
        request()->attributes->set('profile_deletion_mail_sent', true);

        return redirect()->route('profile.security')
            ->with('success', __('account.deletion.link_sent'));
    }

    /**
     * The link in the message. Moves the token out of the address (trackers, browser history,
     * referrers) into the session and changes nothing else.
     */
    public function openDeletionLink(Request $request, string $token): RedirectResponse
    {
        if (! $request->user()->deletionTokenMatches($token)) {
            return $this->deletionRefused(AccountDeletionService::INVALID);
        }

        $request->session()->put(self::DELETION_TOKEN, $token);

        return redirect()->route('profile.delete.review');
    }

    public function showDeletionConfirmation(Request $request): Response|RedirectResponse
    {
        $user = $request->user();

        if (! $user->deletionTokenMatches((string) $request->session()->get(self::DELETION_TOKEN))) {
            return $this->deletionRefused(AccountDeletionService::INVALID);
        }

        return response()->view('profile.pages.delete-account-confirm', [
            'user' => $user,
            'deletion' => $this->accountDeletion->overview($user),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function performDeletion(Request $request): RedirectResponse
    {
        $token = (string) $request->session()->pull(self::DELETION_TOKEN);
        $outcome = $this->accountDeletion->confirm($request->user(), $token);

        if ($outcome !== AccountDeletionService::DELETED) {
            return $this->deletionRefused($outcome);
        }

        // Not logout(): that writes an audit row with this person's IP after it was cleared.
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('home')
            ->with('success', __('account.deletion.deleted'));
    }

    /**
     * Cancel account deletion request.
     */
    public function cancelDeletion(Request $request): RedirectResponse
    {
        $this->accountDeletion->cancel($request->user());

        return redirect()->route('profile.security')
            ->with('success', __('account.deletion.cancelled'));
    }

    private function deletionRefused(string $outcome): RedirectResponse
    {
        $message = match ($outcome) {
            AccountDeletionService::BLOCKED => __('account.deletion.blocked'),
            AccountDeletionService::BUSINESS => __('account.deletion.business'),
            AccountDeletionService::SEND_FAILED => __('account.deletion.send_failed'),
            AccountDeletionService::SUPPRESSED => __('account.deletion.suppressed', [
                'contact' => $this->accountDeletion->contactLine(),
            ]),
            default => __('account.deletion.invalid_link'),
        };

        return redirect()->route('profile.security')->with('error', $message);
    }

    /**
     * Export user data (GDPR Article 20 - Right to data portability).
     *
     * Returns all user's personal data in machine-readable JSON format.
     */
    public function exportData(Request $request, DataExportService $dataExportService): JsonResponse
    {
        $user = $request->user();
        $exportedAt = now();
        $data = $dataExportService->exportUserData($user);

        $this->recordDataExport($request);

        // The notice must never cost the customer the file.
        try {
            $tenant = TenantFeature::currentTenant();

            // Security notice (queued). Brand, logo and URL are resolved here: the worker has no tenant.
            $user->notify(new DataExportCompletedNotification(
                downloadedAt: $exportedAt->format('d.m.Y H:i'),
                securityUrl: route('profile.security'),
                branding: $this->settings->emailBrandingFor($tenant),
                contact: $this->settings->contactDetailsFor($tenant),
                language: $user->preferred_language
            ));
        } catch (\Throwable $e) {
            report($e);
        }

        $filename = __('account.data_export.filename').'-'.$exportedAt->format('Y-m-d').'.json';

        return response()->json($data, 200, [
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Cache-Control' => 'no-store, private',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    /**
     * That a download happened, and by whom - none of the downloaded data.
     */
    private function recordDataExport(Request $request): void
    {
        AuditLog::create([
            'auditable_type' => User::class,
            'auditable_id' => $request->user()->id,
            'event' => AuditLog::EVENT_EXPORTED,
            'old_values' => null,
            'new_values' => ['export' => 'personal_data'],
            'user_id' => $request->user()->id,
            // REMOTE_ADDR only: forwarded headers are client-controlled (same as Auditable).
            'ip_address' => $request->server('REMOTE_ADDR'),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
