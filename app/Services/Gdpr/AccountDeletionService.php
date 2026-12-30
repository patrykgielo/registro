<?php

declare(strict_types=1);

namespace App\Services\Gdpr;

use App\Enums\ExtensionRequestStatus;
use App\Enums\TemplateKey;
use App\Models\Appointment;
use App\Models\Cart;
use App\Models\EmailSuppression;
use App\Models\Inquiry;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organization;
use App\Models\Rental;
use App\Models\User;
use App\Models\UserAddress;
use App\Models\UserVehicle;
use App\Services\Email\EmailService;
use App\Services\TenantObligationService;
use App\Support\Settings\SettingsManager;
use App\Support\TenantFeature;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Customer account deletion (GDPR Art. 17): request, confirm, cancel and what holds it back.
 *
 * The account is shared by every organization the customer has used, so every query here
 * drops the tenant scope on purpose.
 */
class AccountDeletionService
{
    public const SENT = 'sent';

    public const DELETED = 'deleted';

    public const INVALID = 'invalid';

    public const BLOCKED = 'blocked';

    public const BUSINESS = 'business';

    public const SEND_FAILED = 'send_failed';

    public const SUPPRESSED = 'suppressed';

    private const COMPANY_ROLES = ['super-admin', 'admin', 'staff'];

    public function __construct(
        private readonly EmailService $emailService,
        private readonly SettingsManager $settings,
        private readonly AccountAnonymizer $anonymizer
    ) {}

    /**
     * What the profile pages show.
     *
     * @return array{state: string, blockers: list<array{label: string, url: ?string}>, contact: array<string, string>, other_companies: bool, expires_at: ?Carbon}
     */
    public function overview(User $user): array
    {
        $tenant = TenantFeature::currentTenant();
        $business = $this->isCompanyAccount($user);
        $blockers = $business ? [] : $this->blockers($user);
        $pending = $user->hasPendingDeletion();

        return [
            'state' => match (true) {
                $business => 'business',
                $blockers !== [] => 'blocked',
                $pending => 'pending',
                default => 'available',
            },
            'blockers' => $blockers,
            'contact' => $this->settings->contactDetailsFor($tenant),
            'other_companies' => $this->belongsToOtherCompanies($user, $tenant),
            'expires_at' => $pending ? $user->deletionExpiresAt() : null,
        ];
    }

    /**
     * Staff and owners keep their account: the company would lose an administrator.
     * organization_user.role is only a label and former employees keep it, so it does not count.
     */
    public function isCompanyAccount(User $user): bool
    {
        return $user->roles()->whereIn('name', self::COMPANY_ROLES)->exists()
            || Organization::withTrashed()->where('owner_id', $user->id)->exists();
    }

    /**
     * Open matters in any organization. Another organization's are described without a number.
     *
     * @return list<array{label: string, url: ?string}>
     */
    public function blockers(User $user): array
    {
        $tenantId = TenantFeature::currentTenant()?->id;
        $found = [];
        $elsewhere = false;

        $add = function (mixed $organizationId, string $label, ?string $url = null) use ($tenantId, &$found, &$elsewhere): void {
            if ($tenantId === null || (int) $organizationId !== $tenantId) {
                $elsewhere = true;

                return;
            }

            $found[] = ['label' => $label, 'url' => $url];
        };

        $inFlight = TenantObligationService::IN_FLIGHT_ORDER_STATUSES;

        $orders = Order::withoutGlobalScope('organization')
            ->where('user_id', $user->id)
            ->where(fn ($query) => $query->whereIn('status', $inFlight)->orWhere('deposit_status', 'collected'))
            ->orderBy('id')
            ->get();

        $extensionPending = OrderItem::query()
            ->whereIn('order_id', $orders->whereIn('status', $inFlight)->modelKeys())
            ->whereHas('extensionRequests', fn ($query) => $query
                ->withoutGlobalScope('organization')
                ->where('status', ExtensionRequestStatus::Pending->value))
            ->pluck('order_id');

        foreach ($orders as $order) {
            $replace = ['number' => $order->order_number];
            $url = (int) $order->organization_id === $tenantId ? route('orders.show', $order) : null;

            if (in_array((string) $order->status, $inFlight, true)) {
                $add($order->organization_id, __('account.deletion.blockers.order', $replace), $url);
            }

            if ($order->deposit_status === 'collected') {
                $add($order->organization_id, __('account.deletion.blockers.deposit', $replace), $url);
            }

            if ($extensionPending->contains($order->id)) {
                $add($order->organization_id, __('account.deletion.blockers.extension', $replace), $url);
            }
        }

        $rentals = Rental::withoutGlobalScope('organization')
            ->where('customer_id', $user->id)
            ->whereIn('status', TenantObligationService::openRentalStatuses())
            ->orderBy('id')
            ->get();

        foreach ($rentals as $rental) {
            $add($rental->organization_id, __('account.deletion.blockers.rental', [
                'start' => $rental->start_date?->format('d.m.Y'),
                'end' => $rental->end_date?->format('d.m.Y'),
            ]));
        }

        $appointments = Appointment::withoutGlobalScope('organization')
            ->where('customer_id', $user->id)
            ->whereIn('status', TenantObligationService::openAppointmentStatuses())
            ->whereDate('appointment_date', '>=', today()->toDateString())
            ->orderBy('appointment_date')
            ->get();

        foreach ($appointments as $appointment) {
            $add($appointment->organization_id, __('account.deletion.blockers.appointment', [
                'date' => $appointment->appointment_date->format('d.m.Y'),
            ]));
        }

        if ($elsewhere) {
            $found[] = ['label' => __('account.deletion.blockers.other_company'), 'url' => null];
        }

        return $found;
    }

    /**
     * @return string self::SENT, self::SEND_FAILED, self::SUPPRESSED, self::BLOCKED or self::BUSINESS
     */
    public function request(User $user): string
    {
        if ($this->isCompanyAccount($user)) {
            return self::BUSINESS;
        }

        if ($this->blockers($user) !== []) {
            return self::BLOCKED;
        }

        // "Try again later" would never help here.
        if (EmailSuppression::isSuppressed($user->email)) {
            return self::SUPPRESSED;
        }

        // Kept so that a failed send does not take an earlier, still valid link with it.
        $previous = $user->only(['deletion_requested_at', 'deletion_token']);
        $token = $user->requestAccountDeletion();

        try {
            $this->send(TemplateKey::ACCOUNT_DELETION_REQUESTED, $user->preferred_language, $user->email, [
                'customer_name' => $user->name,
                'confirm_url' => route('profile.delete.confirm', ['token' => $token]),
                'cancel_url' => route('profile.security').'#usuniecie-konta',
                'expires_in' => trans_choice(
                    'account.deletion.hours',
                    User::ACCOUNT_DELETION_TTL_HOURS,
                    ['count' => User::ACCOUNT_DELETION_TTL_HOURS],
                    $user->preferred_language
                ),
            ], [
                'user_id' => $user->id,
                // Part of the idempotency key, so that asking again sends again. Not the token.
                'request' => substr(hash('sha256', $token), 0, 16),
            ]);
        } catch (\Exception $e) {
            report($e);
            $user->forceFill($previous)->save();

            return self::SEND_FAILED;
        }

        return self::SENT;
    }

    /**
     * Anonymizes the account. Signing the person out is the caller's job.
     *
     * @return string self::DELETED, self::INVALID, self::BLOCKED or self::BUSINESS
     */
    public function confirm(User $user, string $token): string
    {
        $email = '';
        $language = 'pl';
        $name = '';

        $outcome = DB::transaction(function () use ($user, $token, &$email, &$language, &$name): string {
            // Carts first, then the user row: the order checkout takes (it locks the cart), so
            // the two cannot deadlock and no checkout runs meanwhile. Only checkout uses the cart
            // lock: rentals, appointments and extension requests made elsewhere are not covered.
            Cart::withoutGlobalScope('organization')->where('user_id', $user->id)->lockForUpdate()->get(['id']);
            $account = User::query()->lockForUpdate()->find($user->id);

            if (! $account || ! $account->deletionTokenMatches($token)) {
                return self::INVALID;
            }

            if ($this->isCompanyAccount($account)) {
                return self::BUSINESS;
            }

            if ($this->blockers($account) !== []) {
                return self::BLOCKED;
            }

            $email = $account->email;
            $language = $account->preferred_language;
            $name = $account->name;

            $this->anonymizer->anonymize($account);

            return self::DELETED;
        });

        if ($outcome === self::DELETED) {
            $this->sendCompleted($user->id, $email, $language, $name);
        }

        return $outcome;
    }

    public function cancel(User $user): void
    {
        $user->cancelAccountDeletion();
    }

    /**
     * How to reach the rental company, in one line.
     */
    public function contactLine(): string
    {
        $contact = $this->settings->contactDetailsFor(TenantFeature::currentTenant());

        return implode(', ', array_filter([$contact['email'], $contact['phone']]))
            ?: $this->settings->brandName();
    }

    /**
     * After the commit: a failure here is reported and changes nothing.
     */
    private function sendCompleted(int $userId, string $email, string $language, string $name): void
    {
        try {
            $this->send(TemplateKey::ACCOUNT_DELETION_COMPLETED, $language, $email, [
                'customer_name' => $name,
                'contact' => $this->contactLine(),
            ], ['user_id' => $userId]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  array<string, string>  $variables
     * @param  array<string, int|string>  $metadata
     */
    private function send(TemplateKey $template, string $language, string $recipient, array $variables, array $metadata): void
    {
        $this->emailService->sendFromTemplate(
            $template->value,
            $language,
            $recipient,
            $variables + ['app_name' => $this->settings->brandName()],
            $metadata,
            organization: TenantFeature::currentTenant()
        );
    }

    private function belongsToOtherCompanies(User $user, ?Organization $tenant): bool
    {
        $ids = DB::table('organization_user')->where('user_id', $user->id)->pluck('organization_id');

        $owned = [
            Order::class => 'user_id',
            Rental::class => 'customer_id',
            Appointment::class => 'customer_id',
            Cart::class => 'user_id',
            UserAddress::class => 'user_id',
            UserVehicle::class => 'user_id',
            Inquiry::class => 'user_id',
        ];

        foreach ($owned as $model => $column) {
            $ids = $ids->merge(
                $model::withoutGlobalScope('organization')->where($column, $user->id)->distinct()->pluck('organization_id')
            );
        }

        return $ids->filter()->contains(fn ($id): bool => (int) $id !== $tenant?->id);
    }
}
