<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Events\PasswordResetRequested;
use App\Traits\Auditable;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasName;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, HasName
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use Auditable, HasFactory, HasRoles, InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery, Notifiable;

    /**
     * How long an admin-created user's password-setup link stays valid.
     *
     * Not `config()`: this is a fixed security/business policy tied to this
     * model's own method, not something an environment needs to override, and
     * it must be readable from Blade/Filament strings that quote the number
     * without adding a SettingsManager round-trip -- `User::PASSWORD_SETUP_TTL_HOURS`
     * does that directly.
     *
     * 24h, not 30 minutes: too short for an email reaching a business owner
     * who isn't watching their inbox. Not 7 days either: mail-scanning
     * antivirus follows every link in a message before a human opens it, so a
     * long-lived link gets silently consumed by a bot before the intended
     * recipient ever clicks it. This is entirely separate from Laravel's own
     * password *reset* TTL (`config/auth.php` -> `passwords.users.expire`,
     * still 60 minutes) -- different flow, different token column, must not
     * move together.
     */
    public const PASSWORD_SETUP_TTL_HOURS = 24;

    /** How long the account deletion link and the pending request behind it stay valid. */
    public const ACCOUNT_DELETION_TTL_HOURS = 24;

    /**
     * Fields to exclude from audit logging (sensitive data)
     */
    protected array $auditExclude = [
        'password',
        'remember_token',
        'deletion_token',
        'pending_email_token',
        'app_authentication_secret',
        'app_authentication_recovery_codes',
        'updated_at',
        'created_at',
    ];

    /**
     * Fields to include in audit logging (personal data - GDPR relevant)
     */
    protected array $auditInclude = [
        'first_name',
        'last_name',
        'email',
        'phone_e164',
        'street_name',
        'street_number',
        'city',
        'postal_code',
        'billing_street',
        'billing_building_number',
        'billing_apartment_number',
        'billing_postal_code',
        'billing_city',
        'nip',
        'company_name',
        'customer_type',
        'pesel',
        'regon',
        'krs',
        'sms_consent_given_at',
        'sms_opted_out_at',
        'email_marketing_consent_at',
        'email_marketing_opted_out_at',
        'email_newsletter_consent_at',
        'email_newsletter_opted_out_at',
        'sms_marketing_consent_at',
        'sms_marketing_opted_out_at',
        'deletion_requested_at',
    ];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'first_name',
        'last_name',
        'email',
        'password',
        'email_verified_at',
        'phone_e164',
        'street_name',
        'street_number',
        'city',
        'postal_code',
        'access_notes',
        'preferred_language',
        'sms_consent_given_at',
        'sms_consent_ip',
        'sms_consent_user_agent',
        'sms_opted_out_at',
        'sms_opt_out_method',
        // Billing address fields
        'billing_street',
        'billing_building_number',
        'billing_apartment_number',
        'billing_postal_code',
        'billing_city',
        'nip',
        'company_name',
        // Rental / legal profile fields
        'customer_type',
        'pesel',
        'regon',
        'krs',
        // Profile feature fields
        'max_vehicles',
        'max_addresses',
        'email_marketing_consent_at',
        'email_marketing_consent_ip',
        'email_marketing_opted_out_at',
        'email_newsletter_consent_at',
        'email_newsletter_consent_ip',
        'email_newsletter_opted_out_at',
        'sms_marketing_consent_at',
        'sms_marketing_consent_ip',
        'sms_marketing_opted_out_at',
        'pending_email',
        'pending_email_token',
        'pending_email_expires_at',
        'deletion_requested_at',
        'deletion_token',
        // Password setup fields (admin-created users)
        'password_setup_token',
        'password_setup_expires_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        // Stored in plaintext and enough on its own to set this account's
        // password until it expires, so it must never ride along in a
        // serialized model — an API response, a Livewire payload, a dump.
        'password_setup_token',
        // Same for these two: each confirms an account change on its own.
        'pending_email_token',
        'deletion_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'sms_consent_given_at' => 'datetime',
            'sms_opted_out_at' => 'datetime',
            // Profile feature casts
            'max_vehicles' => 'integer',
            'max_addresses' => 'integer',
            'email_marketing_consent_at' => 'datetime',
            'email_marketing_opted_out_at' => 'datetime',
            'email_newsletter_consent_at' => 'datetime',
            'email_newsletter_opted_out_at' => 'datetime',
            'sms_marketing_consent_at' => 'datetime',
            'sms_marketing_opted_out_at' => 'datetime',
            'pending_email_expires_at' => 'datetime',
            'deletion_requested_at' => 'datetime',
            // Password setup casts
            'password_setup_expires_at' => 'datetime',
        ];
    }

    /**
     * Check if user has given SMS consent and has not opted out.
     */
    public function hasSmsConsent(): bool
    {
        return $this->sms_consent_given_at !== null && $this->sms_opted_out_at === null;
    }

    /**
     * Grant SMS consent with tracking.
     *
     * @param  string|null  $ip  IP address of consent
     * @param  string|null  $userAgent  User agent string
     */
    public function grantSmsConsent(?string $ip = null, ?string $userAgent = null): void
    {
        $this->update([
            'sms_consent_given_at' => now(),
            'sms_consent_ip' => $ip,
            'sms_consent_user_agent' => $userAgent,
            'sms_opted_out_at' => null,
            'sms_opt_out_method' => null,
        ]);

        // Record consent in audit trail (GDPR compliance)
        UserConsent::recordConsent($this, 'sms', 'granted');
    }

    /**
     * Revoke SMS consent (opt-out).
     *
     * @param  string  $method  Opt-out method: 'manual', 'STOP_reply', 'admin'
     */
    public function revokeSmsConsent(string $method = 'manual'): void
    {
        $this->update([
            'sms_opted_out_at' => now(),
            'sms_opt_out_method' => $method,
        ]);

        // Record consent revocation in audit trail (GDPR compliance)
        UserConsent::recordConsent($this, 'sms', 'revoked');
    }

    /**
     * Get the user's full name.
     * Returns concatenation of first_name and last_name.
     */
    public function getFullNameAttribute(): string
    {
        return trim(($this->first_name ?? '').' '.($this->last_name ?? ''));
    }

    /**
     * Get the user's full name via the 'name' attribute.
     *
     * This accessor provides a 'name' attribute by combining first_name and last_name.
     * Used throughout the application by notifications, emails, Blade templates, and API responses.
     *
     * Background: The User model stores names in two separate fields (first_name, last_name)
     * for flexibility, but many parts of the application expect a single 'name' property
     * (notifications, email templates, legacy code). This accessor bridges that gap without
     * requiring changes to all consuming code.
     *
     * @return string Full name (first_name + last_name)
     *
     * @example
     * $user->name         // Returns "Jan Kowalski" (via this accessor)
     * $user->full_name    // Returns "Jan Kowalski" (via getFullNameAttribute)
     * $user->first_name   // Returns "Jan"
     * $user->last_name    // Returns "Kowalski"
     *
     * @see getFullNameAttribute() - Canonical implementation of name concatenation
     * @see getFilamentName() - Used by Filament admin panel (also calls getFullNameAttribute)
     * @since November 2025 - Added to support email notifications and templates
     */
    public function getNameAttribute(): string
    {
        return $this->getFullNameAttribute();
    }

    /**
     * Get the name to display in Filament (avatar, menu, etc.)
     * Required by Filament\Models\Contracts\HasName interface.
     */
    public function getFilamentName(): string
    {
        return $this->getFullNameAttribute();
    }

    /**
     * Get user's preferred language with fallback.
     */
    public function getPreferredLanguageAttribute(?string $value): string
    {
        return $value ?? 'pl';
    }

    /**
     * Get the user's phone number in display format.
     *
     * Converts E.164 format (+48123456789) to user-friendly display format.
     * Returns null if no phone number is set.
     *
     * @return string|null Phone number in display format
     */
    public function getPhoneAttribute(): ?string
    {
        if (empty($this->phone_e164)) {
            return null;
        }

        // Return phone in display format (keep E.164 for consistency with booking wizard)
        return $this->phone_e164;
    }

    public function canAccessPanel(Panel $panel): bool
    {
        // NOTE: Maintenance check is handled by AdminMaintenanceCheck middleware
        // AFTER authentication. Do NOT check maintenance here - it breaks login flow
        // because canAccessPanel() is called during attemptWhen() callback.

        // Platform panel: super-admin only
        if ($panel->getId() === 'platform') {
            return $this->hasRole('super-admin');
        }

        // Admin (tenant) panel: any staff/admin role + must belong to at least one organization
        if ($panel->getId() === 'admin') {
            if (! $this->hasAnyRole(['super-admin', 'admin', 'staff'])) {
                \Log::warning('Unauthorized panel access attempt', [
                    'user' => $this->email,
                    'roles' => $this->roles->pluck('name'),
                    'ip' => request()->ip(),
                ]);

                return false;
            }

            // Layer 2: Session integrity check (prevents session fixation attacks)
            $sessionUserId = auth()->id();
            if ($sessionUserId && $sessionUserId !== $this->id) {
                \Log::critical('Session fixation attack detected', [
                    'session_user_id' => $sessionUserId,
                    'current_user_id' => $this->id,
                    'user' => $this->email,
                    'ip' => request()->ip(),
                ]);

                auth()->logout();
                request()->session()->invalidate();
                request()->session()->regenerateToken();

                return false;
            }

            return true;
        }

        return false;
    }

    // =========================================================================
    // ORGANIZATIONS
    // =========================================================================

    /**
     * Get organizations this user belongs to.
     */
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class, 'organization_user')
            ->withPivot('role')
            ->withTimestamps();
    }

    /**
     * Send the password-reset link through this application's e-mail pipeline.
     *
     * Without this override Laravel's CanResetPassword sends its own stock
     * notification over the `mail` channel — English, unbranded, and bypassing
     * EmailService entirely (no `email_sends` row, no suppression check, no
     * retry semantics) and EmailTemplate (no tenant branding). The tenant could
     * edit a "Reset hasła" template in their panel that was never once used.
     *
     * Dispatches the existing PasswordResetRequested event rather than notifying
     * directly: its listener runs synchronously, still inside this request,
     * which is the only place where the tenant and the request host are
     * resolvable — see PasswordResetNotification's docblock for what breaks when
     * those are read on a queue worker instead.
     *
     * @param  string  $token
     */
    public function sendPasswordResetNotification($token): void
    {
        PasswordResetRequested::dispatch($this, $token);
    }

    /**
     * Check if user belongs to the given organization/tenant.
     * Used by ResolveTenant middleware and LoginController for access authorization.
     */
    public function canAccessTenant(Model $tenant): bool
    {
        return $this->organizations()->whereKey($tenant->getKey())->exists();
    }

    // Helper methods for role checking
    public function isCustomer(): bool
    {
        return $this->hasRole('customer');
    }

    public function isStaff(): bool
    {
        return $this->hasRole('staff');
    }

    public function isAdmin(): bool
    {
        return $this->hasAnyRole(['admin', 'super-admin']);
    }

    // Relationships
    public function staffAppointments()
    {
        return $this->hasMany(Appointment::class, 'staff_id');
    }

    public function customerAppointments()
    {
        return $this->hasMany(Appointment::class, 'customer_id');
    }

    public function rentalsAsCustomer()
    {
        return $this->hasMany(Rental::class, 'customer_id');
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Get the staff schedules (base weekly patterns) for this user.
     */
    public function staffSchedules()
    {
        return $this->hasMany(StaffSchedule::class, 'user_id');
    }

    /**
     * Get the date exceptions for this user.
     */
    public function dateExceptions()
    {
        return $this->hasMany(StaffDateException::class, 'user_id');
    }

    /**
     * Get the vacation periods for this user.
     */
    public function vacationPeriods()
    {
        return $this->hasMany(StaffVacationPeriod::class, 'user_id');
    }

    /**
     * Get the services that this staff member can perform.
     */
    public function services()
    {
        return $this->belongsToMany(Service::class, 'service_staff', 'user_id', 'service_id')
            ->withTimestamps();
    }

    // =========================================================================
    // PROFILE FEATURE: Vehicles & Addresses
    // =========================================================================

    /**
     * Get all vehicles for this user.
     */
    public function vehicles(): HasMany
    {
        return $this->hasMany(UserVehicle::class);
    }

    /**
     * Get the default vehicle for this user.
     */
    public function vehicle(): HasOne
    {
        return $this->hasOne(UserVehicle::class)->where('is_default', true);
    }

    /**
     * Get all saved addresses for this user.
     */
    public function addresses(): HasMany
    {
        return $this->hasMany(UserAddress::class);
    }

    /**
     * Get the default address for this user.
     */
    public function address(): HasOne
    {
        return $this->hasOne(UserAddress::class)->where('is_default', true);
    }

    /**
     * Get all consent history records for this user (GDPR compliance).
     */
    public function consents(): HasMany
    {
        return $this->hasMany(UserConsent::class);
    }

    /**
     * Check if user can add more vehicles.
     */
    public function canAddVehicle(): bool
    {
        return $this->vehicles()->count() < $this->getVehicleLimitAttribute();
    }

    /**
     * Check if user can add more addresses.
     */
    public function canAddAddress(): bool
    {
        return $this->addresses()->count() < $this->getAddressLimitAttribute();
    }

    /**
     * Get the vehicle limit for this user.
     */
    public function getVehicleLimitAttribute(): int
    {
        return $this->max_vehicles ?? 1;
    }

    /**
     * Get the address limit for this user.
     */
    public function getAddressLimitAttribute(): int
    {
        return $this->max_addresses ?? 1;
    }

    // =========================================================================
    // PROFILE FEATURE: Email Marketing Consent
    // =========================================================================

    /**
     * Check if user has email marketing consent (not opted out).
     */
    public function hasEmailMarketingConsent(): bool
    {
        return $this->email_marketing_consent_at !== null
            && $this->email_marketing_opted_out_at === null;
    }

    /**
     * Grant email marketing consent.
     */
    public function grantEmailMarketingConsent(?string $ip = null): void
    {
        $this->update([
            'email_marketing_consent_at' => now(),
            'email_marketing_consent_ip' => $ip,
            'email_marketing_opted_out_at' => null,
        ]);
    }

    /**
     * Revoke email marketing consent.
     */
    public function revokeEmailMarketingConsent(): void
    {
        $this->update([
            'email_marketing_opted_out_at' => now(),
        ]);
    }

    // =========================================================================
    // PROFILE FEATURE: Email Newsletter Consent
    // =========================================================================

    /**
     * Check if user has email newsletter consent (not opted out).
     */
    public function hasEmailNewsletterConsent(): bool
    {
        return $this->email_newsletter_consent_at !== null
            && $this->email_newsletter_opted_out_at === null;
    }

    /**
     * Grant email newsletter consent.
     */
    public function grantEmailNewsletterConsent(?string $ip = null): void
    {
        $this->update([
            'email_newsletter_consent_at' => now(),
            'email_newsletter_consent_ip' => $ip,
            'email_newsletter_opted_out_at' => null,
        ]);
    }

    /**
     * Revoke email newsletter consent.
     */
    public function revokeEmailNewsletterConsent(): void
    {
        $this->update([
            'email_newsletter_opted_out_at' => now(),
        ]);
    }

    // =========================================================================
    // PROFILE FEATURE: SMS Marketing Consent
    // =========================================================================

    /**
     * Check if user has SMS marketing consent (not opted out).
     */
    public function hasSmsMarketingConsent(): bool
    {
        return $this->sms_marketing_consent_at !== null
            && $this->sms_marketing_opted_out_at === null;
    }

    /**
     * Grant SMS marketing consent.
     */
    public function grantSmsMarketingConsent(?string $ip = null): void
    {
        $this->update([
            'sms_marketing_consent_at' => now(),
            'sms_marketing_consent_ip' => $ip,
            'sms_marketing_opted_out_at' => null,
        ]);
    }

    /**
     * Revoke SMS marketing consent.
     */
    public function revokeSmsMarketingConsent(): void
    {
        $this->update([
            'sms_marketing_opted_out_at' => now(),
        ]);
    }

    // =========================================================================
    // PROFILE FEATURE: Email Change Flow
    // =========================================================================

    /**
     * Request email change (generates token, stores pending email).
     *
     * @param  string  $newEmail  The new email to change to
     * @return string The verification token
     */
    public function requestEmailChange(string $newEmail): string
    {
        $token = Str::random(64);

        $this->update([
            'pending_email' => $newEmail,
            'pending_email_token' => $token,
            'pending_email_expires_at' => now()->addHours(24),
        ]);

        return $token;
    }

    /**
     * Confirm email change with token.
     *
     * @param  string  $token  The verification token
     * @return bool True if successful, false if invalid/expired or the address got taken meanwhile
     */
    public function confirmEmailChange(string $token): bool
    {
        if ($this->pending_email_token === null || $this->pending_email === null
            || ! hash_equals($this->pending_email_token, $token)) {
            return false;
        }

        if ($this->pending_email_expires_at && $this->pending_email_expires_at->isPast()) {
            return false;
        }

        $newEmail = $this->pending_email;

        // Free when the change was requested does not mean free now. The caller reports this
        // like an invalid link, so nothing says the address belongs to someone else.
        if (static::where('email', $newEmail)->whereKeyNot($this->getKey())->exists()) {
            $this->cancelEmailChange();

            return false;
        }

        try {
            $this->update([
                'email' => $newEmail,
                'pending_email' => null,
                'pending_email_token' => null,
                'pending_email_expires_at' => null,
                // The deletion link went to the old address.
                'deletion_requested_at' => null,
                'deletion_token' => null,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Taken between the check above and the write. Drop the unsaved attributes first.
            $this->refresh();
            $this->cancelEmailChange();

            return false;
        }

        return true;
    }

    /**
     * A new password ends what was started or remembered under the old one: a pending email
     * change (whoever asked for it keeps the link), a pending deletion request and every
     * "remember me" cookie.
     * Other live sessions end by themselves, see App\Http\Middleware\AuthenticateSession.
     */
    public function revokeAfterPasswordChange(): void
    {
        $this->cancelEmailChange();
        $this->cancelAccountDeletion();

        $this->setRememberToken(Str::random(60));
        $this->save();
    }

    /**
     * Cancel pending email change.
     */
    public function cancelEmailChange(): void
    {
        $this->update([
            'pending_email' => null,
            'pending_email_token' => null,
            'pending_email_expires_at' => null,
        ]);
    }

    /**
     * Check if there's a pending email change.
     */
    public function hasPendingEmailChange(): bool
    {
        return $this->pending_email !== null
            && $this->pending_email_expires_at
            && $this->pending_email_expires_at->isFuture();
    }

    // =========================================================================
    // PROFILE FEATURE: Account Deletion (GDPR Art. 17)
    // =========================================================================

    /**
     * Whether the owner deleted the account (the older placeholder had no random part).
     */
    public function isAnonymized(): bool
    {
        return preg_match('/^deleted_'.$this->id.'(_[a-z0-9]{16})?@deleted\.local$/', (string) $this->email) === 1;
    }

    /**
     * Start a deletion request. Only the hash is stored.
     *
     * @return string The token for the confirmation link
     */
    public function requestAccountDeletion(): string
    {
        $token = Str::random(64);

        $this->update([
            'deletion_requested_at' => now(),
            'deletion_token' => hash('sha256', $token),
        ]);

        return $token;
    }

    public function deletionTokenMatches(string $token): bool
    {
        return $this->hasPendingDeletion()
            && hash_equals((string) $this->deletion_token, hash('sha256', $token));
    }

    public function deletionExpiresAt(): ?Carbon
    {
        if ($this->deletion_token === null || $this->deletion_requested_at === null) {
            return null;
        }

        return $this->deletion_requested_at->copy()->addHours(self::ACCOUNT_DELETION_TTL_HOURS);
    }

    /**
     * Cancel account deletion request.
     */
    public function cancelAccountDeletion(): void
    {
        $this->update([
            'deletion_requested_at' => null,
            'deletion_token' => null,
        ]);
    }

    /**
     * Check if there's a pending deletion request (an expired one does not count).
     */
    public function hasPendingDeletion(): bool
    {
        return $this->deletionExpiresAt()?->isFuture() ?? false;
    }

    // =========================================================================
    // PASSWORD SETUP FLOW (Admin-Created Users)
    // =========================================================================

    /**
     * Initiate password setup for admin-created user.
     *
     * TTL comes from self::PASSWORD_SETUP_TTL_HOURS — never restate the number
     * here. It used to live in four places and they had already drifted apart
     * from the e-mail template that quotes it to the customer.
     *
     * @return string The password setup token
     */
    public function initiatePasswordSetup(): string
    {
        $token = Str::random(64);

        \Log::info('[PASSWORD_SETUP] Token generation started', [
            'user_id' => $this->id,
            'email' => $this->email,
            'token_length' => strlen($token),
            'expires_at' => now()->addHours(self::PASSWORD_SETUP_TTL_HOURS)->toIso8601String(),
        ]);

        try {
            $updated = $this->update([
                'password_setup_token' => $token,
                'password_setup_expires_at' => now()->addHours(self::PASSWORD_SETUP_TTL_HOURS),
            ]);

            if (! $updated) {
                \Log::error('[PASSWORD_SETUP] Update failed (returned false)', [
                    'user_id' => $this->id,
                    'email' => $this->email,
                ]);
                throw new \RuntimeException('Failed to save password setup token');
            }

            // Verify token was actually saved
            $this->refresh();
            if ($this->password_setup_token !== $token) {
                // Never log either token verbatim. This is a live, unexpired
                // bearer credential for taking over the account, and `critical`
                // is precisely the level most likely to be forwarded on to
                // aggregation and paging systems with a wider readership than
                // whoever holds shell on this container. The lengths are enough
                // to tell "wrote nothing" apart from "wrote something else".
                \Log::critical('[PASSWORD_SETUP] Token mismatch after save!', [
                    'user_id' => $this->id,
                    'expected_length' => strlen($token),
                    'actual_length' => strlen((string) $this->password_setup_token),
                ]);
                throw new \RuntimeException('Token verification failed after save');
            }

            \Log::info('[PASSWORD_SETUP] Token saved successfully', [
                'user_id' => $this->id,
                'email' => $this->email,
            ]);

            return $token;
        } catch (\Exception $e) {
            \Log::error('[PASSWORD_SETUP] Exception during token generation', [
                'user_id' => $this->id,
                'email' => $this->email,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }

    /**
     * Complete password setup with token validation.
     *
     * @param  string  $token  The setup token
     * @param  string  $password  The new password (will be hashed)
     * @return bool True if successful, false if invalid/expired
     */
    public function completePasswordSetup(string $token, string $password): bool
    {
        if ($this->password_setup_token !== $token) {
            return false;
        }

        if ($this->password_setup_expires_at && $this->password_setup_expires_at->isPast()) {
            return false;
        }

        $this->update([
            'password' => $password, // Will be hashed by 'hashed' cast
            'password_setup_token' => null,
            'password_setup_expires_at' => null,
        ]);
        $this->revokeAfterPasswordChange();

        return true;
    }
}
