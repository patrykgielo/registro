<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Industry;
use App\Enums\OrganizationLifecycleState;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Organization extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * Default lifecycle_state mirrors the DB column default ('active').
     * Ensures getOriginal('lifecycle_state') is never null on freshly created models,
     * so OrganizationObserver::updating() can always derive a valid $from state.
     */
    protected $attributes = ['lifecycle_state' => 'active'];

    /**
     * Bypass lifecycle-state obligation check in OrganizationObserver::updating().
     * Set to true before calling save() to skip the guard.
     * Reset automatically by OrganizationObserver::saved() after each successful save
     * (saved() fires even on no-op saves, unlike updated()).
     */
    public bool $forceLifecycleTransition = false;

    /**
     * Bypass the delete guard in OrganizationObserver::deleting().
     * Set to true before calling delete() to skip obligation/lifecycle checks.
     * Use only in controlled contexts (tests, CLI offboarding tools).
     */
    public bool $bypassDeleteGuard = false;

    /**
     * Default modules per booking_type.
     * Override per-tenant via settings.modules JSON.
     */
    private const MODULE_DEFAULTS = [
        'time_slot' => ['services', 'bookings', 'website'],
        'item_rental' => ['rentals', 'website'],
        'both' => ['services', 'bookings', 'rentals', 'website'],
    ];

    /**
     * Default feature flags per booking_type.
     * Override per-tenant via settings.features JSON.
     */
    private const FEATURE_DEFAULTS = [
        'time_slot' => [
            'vehicles' => false,
            'mobile_service' => false,
            'service_area' => false,
        ],
        'item_rental' => [
            'vehicles' => false,
            'mobile_service' => false,
            'service_area' => false,
        ],
        'both' => [
            'vehicles' => false,
            'mobile_service' => false,
            'service_area' => false,
        ],
    ];

    protected $fillable = [
        'name',
        'slug',
        'booking_type',
        'industry',
        'owner_id',
        'settings',
        'trial_ends_at',
        // subscription_status, monthly_fee, subscribed_at, subscription_expires_at
        // are intentionally excluded — only super-admin may set them via direct assignment
        // (e.g. $org->subscription_status = 'active'; $org->save()), never mass-assignment.
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'industry' => Industry::class,
        'lifecycle_state' => OrganizationLifecycleState::class,
        'settings' => 'array',
        'trial_ends_at' => 'datetime',
        'closing_initiated_at' => 'datetime',
        'closed_at' => 'datetime',
        'purge_after' => 'datetime',
        'closure_requested_at' => 'datetime',
        'monthly_fee' => 'decimal:2',
        'subscribed_at' => 'datetime',
        'subscription_expires_at' => 'datetime',
    ];

    /**
     * Get the owner of this organization.
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * Get all members (users) of this organization.
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'organization_user')
            ->withPivot('role')
            ->withTimestamps();
    }

    /**
     * Get services belonging to this organization.
     */
    public function services(): HasMany
    {
        return $this->hasMany(Service::class);
    }

    /**
     * Get appointments belonging to this organization.
     */
    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    /**
     * Get rental categories belonging to this organization.
     */
    public function rentalCategories(): HasMany
    {
        return $this->hasMany(RentalCategory::class);
    }

    /**
     * Get rental services (item_rental type) belonging to this organization.
     */
    public function rentalItems(): HasMany
    {
        return $this->hasMany(Service::class)->where('service_type', \App\Enums\ServiceType::ItemRental->value);
    }

    /**
     * Get rentals belonging to this organization.
     */
    public function rentals(): HasMany
    {
        return $this->hasMany(Rental::class);
    }

    /**
     * Get orders belonging to this organization.
     *
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * Get settings for this organization.
     */
    public function settingRecords(): HasMany
    {
        return $this->hasMany(Setting::class);
    }

    /**
     * Check if this organization supports item rentals.
     */
    public function supportsRentals(): bool
    {
        return in_array($this->booking_type, ['item_rental', 'both']);
    }

    /**
     * Whether the tenant talks about "Produkty" (a pure rental business) rather than "Usługi".
     * The single source for the panel labels; both ServiceResource and the CMS content-type picker
     * read it, so they cannot disagree.
     */
    public function usesRentalTerminology(): bool
    {
        return $this->booking_type === 'item_rental';
    }

    /**
     * Check if this organization supports time-slot appointments.
     */
    public function supportsAppointments(): bool
    {
        return in_array($this->booking_type, ['time_slot', 'both']);
    }

    /**
     * Check if organization is on trial.
     */
    public function onTrial(): bool
    {
        return $this->trial_ends_at !== null && $this->trial_ends_at->isFuture();
    }

    /**
     * Check if organization trial has expired.
     */
    public function trialExpired(): bool
    {
        return $this->trial_ends_at !== null && $this->trial_ends_at->isPast();
    }

    /**
     * Check if organization has an active paid subscription.
     */
    public function isSubscribed(): bool
    {
        return $this->subscription_status === 'active';
    }

    /**
     * Check if organization is in trial period (by subscription_status column).
     */
    public function isTrial(): bool
    {
        return $this->subscription_status === 'trial';
    }

    /**
     * Get all SaaS payments recorded for this tenant.
     *
     * @return HasMany<TenantPayment, $this>
     */
    public function tenantPayments(): HasMany
    {
        return $this->hasMany(TenantPayment::class);
    }

    /**
     * Get a setting value with fallback to global defaults.
     */
    public function getSetting(string $key, mixed $default = null): mixed
    {
        $value = data_get($this->settings, $key);

        return $value !== null ? $value : $default;
    }

    /**
     * Check if a feature is enabled for this organization.
     * Priority: explicit override > industry defaults > booking_type defaults.
     */
    public function hasFeature(string $feature): bool
    {
        $override = data_get($this->settings, "features.{$feature}");

        if ($override !== null) {
            return (bool) $override;
        }

        if ($this->industry !== null) {
            $industryDefaults = $this->industry->defaultFeatures();
            if (isset($industryDefaults[$feature])) {
                return $industryDefaults[$feature];
            }
        }

        return self::FEATURE_DEFAULTS[$this->booking_type][$feature] ?? false;
    }

    /**
     * Enable a feature for this organization.
     */
    public function enableFeature(string $feature): void
    {
        $settings = $this->settings ?? [];
        data_set($settings, "features.{$feature}", true);
        $this->update(['settings' => $settings]);
    }

    /**
     * Disable a feature for this organization.
     */
    public function disableFeature(string $feature): void
    {
        $settings = $this->settings ?? [];
        data_set($settings, "features.{$feature}", false);
        $this->update(['settings' => $settings]);
    }

    /**
     * Check if a module is enabled for this organization.
     * Priority: explicit override > industry defaults > booking_type defaults.
     */
    public function hasModule(string $module): bool
    {
        $override = data_get($this->settings, "modules.{$module}");

        if ($override !== null) {
            return (bool) $override;
        }

        if ($this->industry !== null) {
            return in_array($module, $this->industry->defaultModules(), true);
        }

        return in_array($module, self::MODULE_DEFAULTS[$this->booking_type] ?? [], true);
    }

    /**
     * Enable a module for this organization.
     */
    public function enableModule(string $module): void
    {
        $settings = $this->settings ?? [];
        data_set($settings, "modules.{$module}", true);
        $this->update(['settings' => $settings]);
    }

    /**
     * Disable a module for this organization.
     */
    public function disableModule(string $module): void
    {
        $settings = $this->settings ?? [];
        data_set($settings, "modules.{$module}", false);
        $this->update(['settings' => $settings]);
    }

    /**
     * Get industry-specific terminology.
     * Falls back to default terms if no industry set.
     */
    public function term(string $key): string
    {
        $defaults = [
            'service' => 'usługa',
            'booking' => 'rezerwacja',
            'customer' => 'klient',
        ];

        if ($this->industry !== null) {
            return $this->industry->terminology()[$key] ?? $defaults[$key] ?? $key;
        }

        return $defaults[$key] ?? $key;
    }
}
