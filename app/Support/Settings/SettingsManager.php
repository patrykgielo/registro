<?php

declare(strict_types=1);

namespace App\Support\Settings;

use App\Enums\CategoryTileLayout;
use App\Enums\ProductCardStyle;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Setting;
use App\Services\Payment\Przelewy24Service;
use App\Support\Storefront\ContactBarColours;
use App\Support\TenantFeature;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * SettingsManager Service
 *
 * Manages application settings with caching and dot notation support.
 * Singleton service registered in AppServiceProvider.
 */
class SettingsManager
{
    /**
     * Cache duration in seconds (1 hour).
     */
    private const CACHE_TTL = 3600;

    /**
     * Cache key prefix.
     */
    private const CACHE_PREFIX = 'settings';

    /**
     * Cached to mean "no row". Never a caller's default, and on a tenant's key never the inherited
     * global value (see getForOrganization()). The text keeps "tenant": tenant keys kept their name,
     * so entries the previous code cached must still read as "no row".
     */
    private const ROW_MISS = "\0__settings_tenant_row_miss__\0";

    /**
     * What a setting is when nothing is stored. Readers fall back to these and the settings pages fill
     * their forms with them, so saving an untouched tab cannot change how the application behaves.
     */
    public const DEFAULTS = [
        'general.vat_rate' => 23,
        'booking.booking_enabled' => true,
        'auth.registration_enabled' => true,
        'design.use_logo_in_emails' => true,
        'design.use_color_in_emails' => true,
        'sms.enabled' => true,
        'sms.send_booking_confirmation' => true,
        'sms.send_admin_confirmation' => true,
        'checkout.settlement_online_enabled' => true,
        'checkout.settlement_offline_enabled' => true,
        'checkout.offline_reservation_hold_hours' => 48,
        'checkout.terms_label' => 'Akceptuję Regulamin Wypożyczalni i zapoznałem/am się z warunkami najmu sprzętu.',
        'checkout.rodo_label' => 'Wyrażam zgodę na przetwarzanie moich danych osobowych przez {org_name} w celu realizacji umowy najmu zgodnie z art. 6 ust. 1 lit. b) RODO. Dane będą przechowywane przez 5 lat od zakończenia umowy.',
        'checkout.withdrawal_label' => 'Przyjmuję do wiadomości, że w związku z określeniem terminów wynajmu (art. 38 ust. 1 pkt 12 Ustawy o Prawach Konsumenta) nie przysługuje mi prawo odstąpienia od umowy na odległość.',
        'checkout.deposit_policy_note' => 'Kaucja pobierana gotówką / kartą przy odbiorze sprzętu. Zwracana po oddaniu sprzętu w stanie nienaruszonym.',
    ];

    /** Keys for which a stored blank also means the default. */
    private const BLANK_MEANS_DEFAULT = [
        'general.vat_rate',
        'checkout.offline_reservation_hold_hours',
        'checkout.terms_label',
        'checkout.rodo_label',
        'checkout.withdrawal_label',
    ];

    /**
     * Get a setting value by dot notation path.
     *
     * Tenant-aware: checks tenant-specific setting first, falls back to global default.
     *
     * Example: get('booking.business_hours_start', '09:00')
     *
     * @param  string  $path  Dot notation path (group.key)
     * @param  mixed  $default  Default value if setting not found
     */
    public function get(string $path, mixed $default = null): mixed
    {
        return $this->getForOrganization($path, TenantFeature::currentTenant(), $default);
    }

    /**
     * Set a setting value by dot notation path.
     *
     * Example: set('booking.business_hours_start', '10:00')
     *
     * WARNING: targets TenantFeature::currentTenant() ?? null — i.e. the GLOBAL row —
     * whenever no tenant is resolved. That is correct from the Filament admin panel (a
     * real tenant is always resolved there) but is a footgun from `artisan tinker` or a
     * console command run with no ambient tenant context: it writes the row EVERY tenant
     * without their own override inherits from, while an operator who typed `set(...)`
     * expecting to fix one tenant's setting may not realize that. setGlobal()'s own
     * docblock already warns about the opposite direction — until VULN-003 Layer 8
     * (2026-08-31), a stale `session('tenant_id')` could silently tenant-scope an
     * intended-global write (models.md's GOTCHA LC-9; that specific fallback branch is
     * now gone from every real HTTP request) — this is the missing warning for this
     * method. Not currently reachable through any path this codebase's Filament panels
     * use (found in review, 2026-08-14).
     *
     * @param  string  $path  Dot notation path (group.key)
     * @param  mixed  $value  Value to store
     */
    public function set(string $path, mixed $value): bool
    {
        [$group, $key] = $this->parsePath($path);

        // Wrap scalar values in array for JSON storage
        $jsonValue = is_array($value) ? $value : [$value];

        $tenantId = $this->getCurrentTenantId();

        Setting::withoutGlobalScope('organization')->updateOrCreate(
            [
                'organization_id' => $tenantId,
                'group' => $group,
                'key' => $key,
            ],
            ['value' => $jsonValue]
        );

        $this->clearCacheAfterWrite($group, $key);

        return true;
    }

    /** Remove the current company's own value, so that it follows the platform's again. */
    public function resetToPlatform(string $path): void
    {
        [$group, $key] = $this->parsePath($path);
        $tenantId = $this->getCurrentTenantId();

        if ($tenantId === null) {
            return;
        }

        Setting::withoutGlobalScope('organization')
            ->where('organization_id', $tenantId)
            ->group($group)
            ->key($key)
            ->delete();

        $this->clearCacheAfterWrite($group, $key);
    }

    /** Again after the commit: until then another request can still read, and cache, the old row. */
    private function clearCacheAfterWrite(string $group, string $key): void
    {
        $this->clearCache($group, $key);

        if (DB::transactionLevel() > 0) {
            DB::afterCommit(fn () => $this->clearCache($group, $key));
        }
    }

    /**
     * Read a platform-GLOBAL setting (organization_id IS NULL), bypassing tenant
     * resolution entirely. Use from the platform panel, which never resolves a tenant
     * of its own — this keeps the lookup correct regardless of TenantFeature's
     * resolution order. Originally written to also guard against a stale session
     * `tenant_id` (left by a prior subdomain visit) scoping the lookup; that fallback
     * branch is now gone from every real HTTP request as of VULN-003 Layer 8
     * (2026-08-31) — see TenantFeature::currentTenant().
     */
    public function getGlobal(string $path, mixed $default = null): mixed
    {
        [$group, $key] = $this->parsePath($path);

        $value = Cache::remember($this->globalCacheKey($group, $key), self::CACHE_TTL, function () use ($group, $key) {
            $setting = Setting::withoutGlobalScope('organization')
                ->whereNull('organization_id')
                ->group($group)
                ->key($key)
                ->first();

            return $setting ? $this->unwrapValue($setting->value) : self::ROW_MISS;
        });

        return $value === self::ROW_MISS ? $default : $value;
    }

    /**
     * Write a platform-GLOBAL setting (organization_id IS NULL), bypassing tenant
     * resolution. Counterpart to getGlobal() — see its docblock for why.
     */
    public function setGlobal(string $path, mixed $value): bool
    {
        [$group, $key] = $this->parsePath($path);

        // withoutEvents mutes the Setting model's BelongsToOrganization `creating` hook,
        // which would otherwise auto-fill organization_id from whatever tenant
        // TenantFeature::currentTenant() resolves in the calling context and scope this
        // "global" write to that tenant instead. Originally guarding specifically against
        // a stale session tenant_id (left by a prior subdomain visit); that fallback
        // branch is now gone from every real HTTP request as of VULN-003 Layer 8
        // (2026-08-31), but the guard stays — defense-in-depth against any future
        // ambient-tenant context (including the narrow Livewire::test()-only escape
        // hatch that branch still has), not just the original session case.
        // withoutGlobalScope skips the read-side tenant filter when matching the
        // existing row.
        Setting::withoutEvents(function () use ($group, $key, $value) {
            Setting::withoutGlobalScope('organization')->updateOrCreate(
                ['organization_id' => null, 'group' => $group, 'key' => $key],
                ['value' => is_array($value) ? $value : [$value]]
            );
        });

        Cache::forget($this->globalCacheKey($group, $key));
        Cache::forget(self::CACHE_PREFIX.':tenant:global:'.$group);

        return true;
    }

    /**
     * Not `settings:tenant:global:…`: the previous code cached callers' defaults under that key, and
     * a new name leaves those entries to expire unread after a deploy.
     */
    private function globalCacheKey(string $group, string $key): string
    {
        return self::CACHE_PREFIX.":global:{$group}:{$key}";
    }

    /**
     * Read a setting scoped to an EXPLICITLY given organization (or none), bypassing
     * currentTenant() resolution entirely.
     *
     * Use when the calling context has already deterministically resolved the tenant for
     * THIS request (e.g. the `tenant` request attribute set by ResolveTenant) — see
     * CheckRegistrationEnabled for the motivating case. Originally written to also guard
     * against a stale `session('tenant_id')` left by a prior subdomain visit
     * (currentTenant()'s 3rd fallback branch); that branch is now gone from every real
     * HTTP request as of VULN-003 Layer 8 (2026-08-31), but explicit-organization
     * scoping remains correct on its own merits — it doesn't depend on ambient
     * request/session state at all.
     *
     * A tenant with no row of its own INHERITS the global value — that inherited value is
     * NEVER cached under the tenant's own cache key (only "this tenant has no row of its
     * own" is, via ROW_MISS). The inherited read instead delegates to getGlobal(),
     * which caches under the global key that setGlobal() already invalidates correctly.
     * Caching the inherited value under the tenant key was the original bug here
     * (2026-08-14, feature/settings-store-disconnect code review): setGlobal()'s
     * invalidation only ever clears the global key, so a tenant that had already read
     * (and cached) the OLD inherited value kept serving it for up to CACHE_TTL after an
     * operator corrected the global default — see SettingsManagerGlobalInvalidationTest.
     */
    public function getForOrganization(string $path, ?Organization $organization, mixed $default = null): mixed
    {
        [$group, $key] = $this->parsePath($path);
        $tenantId = $organization?->id;

        if ($tenantId) {
            $tenantValue = $this->tenantRowValue($group, $key, $tenantId);

            if ($tenantValue !== self::ROW_MISS) {
                return $tenantValue;
            }
        }

        return $this->getGlobal($path, $default);
    }

    /**
     * The organization's OWN value, or null - never the global row. For settings that point at the
     * organization's own records, where an inherited id would be somebody else's.
     */
    public function getOwnForOrganization(string $path, Organization $organization): mixed
    {
        [$group, $key] = $this->parsePath($path);
        $value = $this->tenantRowValue($group, $key, $organization->id);

        return $value === self::ROW_MISS ? null : $value;
    }

    private function tenantRowValue(string $group, string $key, int $tenantId): mixed
    {
        $cacheKey = self::CACHE_PREFIX.":tenant:{$tenantId}:{$group}:{$key}";

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($group, $key, $tenantId) {
            $setting = Setting::withoutGlobalScope('organization')
                ->where('organization_id', $tenantId)
                ->group($group)
                ->key($key)
                ->first();

            return $setting ? $this->unwrapValue($setting->value) : self::ROW_MISS;
        });
    }

    /**
     * Bulk update multiple groups of settings.
     *
     * Example: updateGroups(['booking' => ['business_hours_start' => '10:00'], 'email' => [...]])
     *
     * @param  array<string, array<string, mixed>>  $groups  Associative array of groups and their key-value pairs
     */
    public function updateGroups(array $groups): bool
    {
        foreach ($groups as $group => $settings) {
            foreach ($settings as $key => $value) {
                $this->set("{$group}.{$key}", $value);
            }
        }

        return true;
    }

    /**
     * Get all settings grouped by group.
     *
     * Returns: ['booking' => ['business_hours_start' => '09:00', ...], 'email' => [...]]
     *
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        $tenantId = $this->getCurrentTenantId();
        $query = Setting::withoutGlobalScope('organization');

        if ($tenantId) {
            // Get global defaults + tenant overrides (tenant wins)
            $query->where(function ($q) use ($tenantId) {
                $q->whereNull('organization_id')
                    ->orWhere('organization_id', $tenantId);
            });
        } else {
            $query->whereNull('organization_id');
        }

        $settings = $query->get();
        $grouped = [];

        foreach ($settings as $setting) {
            $value = $this->unwrapValue($setting->value);
            $groupKey = $setting->group.'.'.$setting->key;

            // Tenant setting overrides global
            if ($setting->organization_id !== null || ! array_key_exists($setting->key, $grouped[$setting->group] ?? [])) {
                $grouped[$setting->group][$setting->key] = $value;
            }
        }

        return $grouped;
    }

    /**
     * all() for filling a settings form: every key in DEFAULTS holds the value the application uses.
     *
     * @return array<string, array<string, mixed>>
     */
    public function allWithDefaults(): array
    {
        $settings = $this->all();

        foreach (array_keys(self::DEFAULTS) as $path) {
            [$group, $key] = $this->parsePath($path);
            $settings[$group][$key] = $this->valueOrDefault($path);
        }

        return $settings;
    }

    /** A key listed in DEFAULTS, as the application uses it. */
    private function valueOrDefault(string $path): mixed
    {
        $default = self::DEFAULTS[$path];
        $value = $this->get($path, $default);

        return in_array($path, self::BLANK_MEANS_DEFAULT, true) && $this->isBlankText($value) ? $default : $value;
    }

    /** Nothing a reader would see, including the empty paragraph or hard spaces an editor leaves behind. */
    private function isBlankText(mixed $value): bool
    {
        if (! is_string($value)) {
            return $value === null;
        }

        $text = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return preg_replace('/[\s\x{00A0}]+/u', '', $text) === '';
    }

    /**
     * Get all settings for a specific group.
     *
     * Example: group('booking') returns ['business_hours_start' => '09:00', ...]
     *
     * @param  string  $group  Group name
     * @return array<string, mixed>
     */
    public function group(string $group): array
    {
        $cacheKey = $this->getCacheKey($group);

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($group) {
            $tenantId = $this->getCurrentTenantId();
            $query = Setting::withoutGlobalScope('organization')->group($group);

            if ($tenantId) {
                $query->where(function ($q) use ($tenantId) {
                    $q->whereNull('organization_id')
                        ->orWhere('organization_id', $tenantId);
                });
            } else {
                $query->whereNull('organization_id');
            }

            $settings = $query->get();
            $result = [];

            foreach ($settings as $setting) {
                $value = $this->unwrapValue($setting->value);

                // Tenant setting overrides global
                if ($setting->organization_id !== null || ! array_key_exists($setting->key, $result)) {
                    $result[$setting->key] = $value;
                }
            }

            return $result;
        });
    }

    /**
     * Parse dot notation path into group and key.
     *
     * @param  string  $path  Dot notation path (e.g., 'booking.business_hours_start')
     * @return array{0: string, 1: string} [group, key]
     *
     * @throws \InvalidArgumentException
     */
    private function parsePath(string $path): array
    {
        $parts = explode('.', $path, 2);

        if (count($parts) !== 2) {
            throw new \InvalidArgumentException(
                "Invalid setting path: {$path}. Expected format: 'group.key'"
            );
        }

        return $parts;
    }

    /**
     * Generate cache key for a setting.
     *
     * @param  string  $group  Group name
     * @param  string|null  $key  Setting key (optional)
     */
    /**
     * Unwrap single-element scalar arrays for consistency.
     * Preserves arrays (Repeater data) even if they have one item.
     */
    private function unwrapValue(mixed $value): mixed
    {
        if (is_array($value) && count($value) === 1 && array_key_exists(0, $value) && ! is_array($value[0])) {
            return $value[0];
        }

        return $value;
    }

    /**
     * Get current tenant ID from Filament or public request context.
     */
    private function getCurrentTenantId(): ?int
    {
        return TenantFeature::currentTenant()?->id;
    }

    private function getCacheKey(string $group, ?string $key = null): string
    {
        $tenantId = $this->getCurrentTenantId() ?? 'global';
        $prefix = self::CACHE_PREFIX.":tenant:{$tenantId}";

        if ($key === null) {
            return "{$prefix}:{$group}";
        }

        return "{$prefix}:{$group}:{$key}";
    }

    /**
     * Clear cache for a specific setting or entire group.
     *
     * @param  string  $group  Group name
     * @param  string|null  $key  Setting key (optional, clears entire group if null)
     */
    private function clearCache(string $group, ?string $key = null): void
    {
        if ($key === null) {
            // Clear entire group cache
            Cache::forget($this->getCacheKey($group));
        } else {
            // Clear specific setting cache
            Cache::forget($this->getCacheKey($group, $key));
            // Also clear group cache as it contains this setting
            Cache::forget($this->getCacheKey($group));
            // set() without a tenant writes the global row, which getGlobal() caches separately.
            Cache::forget($this->globalCacheKey($group, $key));
        }
    }

    /**
     * Get tenant VAT rate percentage.
     */
    public function vatRate(): int
    {
        return (int) $this->valueOrDefault('general.vat_rate');
    }

    /**
     * Calculate net price from gross (brutto → netto).
     */
    public function nettoPrice(float $brutto): float
    {
        return round($brutto / (1 + $this->vatRate() / 100), 2);
    }

    // ========================================================================
    // Helper Methods for Common Setting Groups
    // ========================================================================

    /**
     * Get all booking configuration settings.
     *
     * @return array<string, mixed>
     */
    public function bookingConfiguration(): array
    {
        return $this->group('booking');
    }

    /**
     * Get booking business hours.
     *
     * @return array{start: string, end: string}
     */
    public function bookingBusinessHours(): array
    {
        return [
            'start' => $this->get('booking.business_hours_start', '09:00'),
            'end' => $this->get('booking.business_hours_end', '18:00'),
        ];
    }

    /**
     * Get advance booking hours requirement.
     */
    public function advanceBookingHours(): int
    {
        return (int) $this->get('booking.advance_booking_hours', 24);
    }

    /**
     * Get cancellation policy hours.
     */
    public function cancellationHours(): int
    {
        return (int) $this->get('booking.cancellation_hours', 24);
    }

    /**
     * Get time slot interval in minutes.
     */
    public function slotIntervalMinutes(): int
    {
        return (int) $this->get('booking.slot_interval_minutes', 30);
    }

    /**
     * Get service location types for booking wizard.
     *
     * @return array<int, array{name: string, icon: string|null, description: string|null}>
     */
    public function serviceLocationTypes(): array
    {
        $types = $this->get('booking_wizard.service_location_types', []);

        return is_array($types) ? $types : [];
    }

    /**
     * Get all map configuration settings.
     *
     * @return array<string, mixed>
     */
    public function mapConfiguration(): array
    {
        return $this->group('map');
    }

    /**
     * Check if online booking (time-slot appointments) is enabled.
     * Returns false for rental-only tenants regardless of the setting.
     */
    public function isBookingEnabled(): bool
    {
        $tenant = TenantFeature::currentTenant();

        // Rental-only tenants (item_rental) never support appointment booking
        if ($tenant && ! $tenant->supportsAppointments()) {
            return false;
        }

        return (bool) $this->valueOrDefault('booking.booking_enabled');
    }

    /**
     * Check if the rental (cart/checkout) flow is enabled.
     *
     * Returns true for 'item_rental' and 'both' booking types.
     * Returns false for 'time_slot'-only organizations.
     *
     * When no tenant is resolved, returns true and defers the 404 decision
     * to the controller (consistent with how isBookingEnabled behaves).
     */
    public function isRentalEnabled(): bool
    {
        $tenant = TenantFeature::currentTenant();

        if ($tenant === null) {
            return true;
        }

        return $tenant->supportsRentals();
    }

    /**
     * Check if customers can request rental order extensions.
     */
    public function isRentalExtensionEnabled(): bool
    {
        return (bool) $this->get('rentals.rental_extension_enabled', false);
    }

    /**
     * Whether Przelewy24 checkout is offered. Default on.
     *
     * The tenant toggle is necessary but NOT sufficient: a gateway with no
     * credentials on this machine cannot take money no matter what the tenant
     * ticked. Offering it anyway is how a customer ends up creating an order
     * that is immediately cancelled again (production, 2026-08-16). The env
     * side of that question lives in Przelewy24Service::isConfigured().
     */
    public function isOnlineSettlementEnabled(): bool
    {
        return (bool) $this->valueOrDefault('checkout.settlement_online_enabled')
            && Przelewy24Service::isConfigured();
    }

    /**
     * Whether "pay at pickup" (cash/bank transfer, settled in person) is
     * offered. Default on for every organization; it is switched off in
     * SystemSettings' checkout tab, not switched on. See
     * app/docs/features/payment-settlement-modes.md, "Faza 1a".
     */
    public function isOfflineSettlementEnabled(): bool
    {
        return (bool) $this->valueOrDefault('checkout.settlement_offline_enabled');
    }

    /**
     * Settlement methods available to the customer at checkout, in display
     * order. Fail-safe: NEVER returns an empty list — if a tenant somehow
     * disabled both (e.g. mid-edit in the settings panel), online is kept as
     * the guaranteed fallback rather than making checkout impossible.
     *
     * That fallback can therefore still name a gateway that is not configured.
     * It is a last resort, not a promise: CheckoutController::submit() turns
     * the resulting PaymentGatewayNotConfiguredException into a plain-language
     * refusal with the order cancelled and the cart restored — never a 500.
     *
     * @return list<string> subset of ['online', 'offline']
     */
    public function availableSettlementMethods(): array
    {
        $methods = [];

        if ($this->isOnlineSettlementEnabled()) {
            $methods[] = 'online';
        }

        if ($this->isOfflineSettlementEnabled()) {
            $methods[] = 'offline';
        }

        return $methods === [] ? ['online'] : $methods;
    }

    /**
     * How many hours an offline-settlement (pay-at-pickup) reservation holds
     * its inventory before `orders:cleanup-expired` cancels it. Unlike the
     * online flow's fixed 20-minute TTL (CartService::convertToOrder()) —
     * there's no P24 gateway session to wait on here, so the hold is
     * inherently longer and tenant-configurable. Clamped to [1, 168] hours
     * (1h–7 days): a misconfigured value must not cancel a cash reservation
     * near-instantly, nor block inventory indefinitely.
     */
    public function offlineReservationHoldHours(): int
    {
        return max(1, min(168, (int) $this->valueOrDefault('checkout.offline_reservation_hold_hours')));
    }

    /**
     * A consent text on the checkout page, never blank: `terms_label`, `rodo_label` (may hold
     * `{org_name}`) or `withdrawal_label`. HTML as stored — sanitise where it is printed.
     */
    public function consentText(string $key): string
    {
        return (string) $this->valueOrDefault("checkout.{$key}");
    }

    /** The optional note under the deposit: a company that saved it blank wants none. */
    public function depositPolicyNote(): string
    {
        return (string) $this->valueOrDefault('checkout.deposit_policy_note');
    }

    /**
     * Whether PESEL is required for natural-person customers at checkout.
     * Default false — data minimization: PESEL is not used anywhere downstream
     * of checkout (not on handover/return protocols, not needed for identity
     * verification at pickup — see the corrected hint text in
     * checkout/show.blade.php), so collecting it is an explicit tenant opt-in
     * rather than the default. Regardless of this setting, a PESEL the
     * customer DOES submit is still checksum-validated (ValidPolishPESEL) —
     * this only controls whether the field is mandatory, never whether it is
     * validated once present.
     *
     * Named `checkout.pesel_required` (not `checkout.required_fields.pesel`)
     * to match the existing flat-boolean shape of this settings group
     * (`settlement_online_enabled`, `settlement_offline_enabled`); a future
     * per-field toggle follows the same `checkout.{field}_required` +
     * `is{Field}Required()` pattern rather than a new structure.
     */
    public function isPeselRequired(): bool
    {
        return (bool) $this->get('checkout.pesel_required', false);
    }

    /**
     * Check if user registration is enabled.
     */
    public function isRegistrationEnabled(): bool
    {
        return $this->isRegistrationEnabledFor(TenantFeature::currentTenant());
    }

    /**
     * Check if user registration is enabled for an EXPLICITLY given organization
     * (or none), bypassing currentTenant()/session-fallback resolution.
     *
     * @see getForOrganization()
     */
    public function isRegistrationEnabledFor(?Organization $organization): bool
    {
        return (bool) $this->getForOrganization('auth.registration_enabled', $organization, self::DEFAULTS['auth.registration_enabled']);
    }

    /** The contact bar above the storefront header. */
    public function isContactBarEnabled(): bool
    {
        return (bool) $this->get('contact_bar.enabled', true);
    }

    /** The "call" / "ask" buttons at the bottom of a phone screen. */
    public function isContactDockEnabled(): bool
    {
        return (bool) $this->get('contact_bar.phone_buttons_enabled', true);
    }

    /** One of ContactBarColours::CHOICES. */
    public function contactBarColour(): string
    {
        $colour = $this->get('contact_bar.colour', ContactBarColours::DARK);

        return in_array($colour, ContactBarColours::CHOICES, true) ? $colour : ContactBarColours::DARK;
    }

    /** #rrggbb or null; used only when the colour is "custom". */
    public function contactBarCustomColour(): ?string
    {
        $colour = $this->get('contact_bar.custom_colour');

        return ContactBarColours::isColour($colour) ? strtolower($colour) : null;
    }

    /**
     * Get all contact information settings.
     *
     * @return array<string, mixed>
     */
    public function contactInformation(): array
    {
        return $this->group('contact');
    }

    /**
     * The canonical, single place that reads a tenant's contact details from the
     * `settings` TABLE — what SystemSettings' Contact tab actually writes, tenant row
     * falling back to the global row via getForOrganization(). Every caller that needs
     * a tenant's address/phone/email for a customer-facing surface (order-paid email,
     * handover/return protocol PDFs, the customer's own order page) MUST go through
     * this method rather than reading $organization->settings directly.
     *
     * Why this exists: three call sites independently hand-rolled this same five-key
     * lookup, and two of the three reached for the WRONG store — organizations.settings,
     * the unrelated JSON column that only ever holds modules/features/location — with
     * nobody noticing for as long as the feature existed (feature/settings-store-disconnect,
     * 2026-08-14; full incident account in tenant-branding.md's "two settings stores"
     * section). A docblock on each copy saying "read via getForOrganization(), not the
     * JSON column" is a convention the next caller can still get wrong by copy-pasting
     * the wrong sibling. A single accessor that already reads the correct store makes
     * that mistake structurally impossible instead: there is no store decision left for
     * a new caller to get wrong, only formatting.
     *
     * Deliberately returns the five RAW fields, not a pre-assembled "address_line, city"
     * string — the three current callers each want a different SHAPE (the notification
     * and the PDF combine address_line+postal_code+city into one display string, the
     * customer's own order page renders them as two separate <dt>/<dd> lines) and none of
     * that formatting choice is where the actual bug was. Combine the raw fields at each
     * call site as needed; do not add a second "assembled" variant of this method for
     * that — see this docblock the next time you're tempted to.
     *
     * @return array{address_line: string, postal_code: string, city: string, phone: string, email: string}
     */
    public function contactDetailsFor(?Organization $organization): array
    {
        return [
            'address_line' => (string) $this->getForOrganization('contact.address_line', $organization, ''),
            'postal_code' => (string) $this->getForOrganization('contact.postal_code', $organization, ''),
            'city' => (string) $this->getForOrganization('contact.city', $organization, ''),
            'phone' => (string) $this->getForOrganization('contact.phone', $organization, ''),
            'email' => (string) $this->getForOrganization('contact.email', $organization, ''),
        ];
    }

    /**
     * Faza 6 krok 6.5 (plan-wdrozenia.md, ClickUp 86cbahqhb) — the single place that
     * decides WHICH address is "where the customer picks up/returns equipment" for a
     * given order: the order's own checkout-time snapshot
     * (`pickup_location_name`/`pickup_location_address`, Faza 6 krok 6.3,
     * `CartService::convertToOrder()`) when one exists, falling back to
     * contactDetailsFor() — today's exact behaviour — when it doesn't (orders placed
     * before this feature, or a tenant with no locations at all). Deliberately reads
     * the ORDER's snapshot, never the live Location row: the address on the row can
     * change after checkout (rename, house move), but a document already
     * shown/emailed to the customer must keep saying what was true at checkout —
     * same reasoning as the snapshot columns' own migration docblock
     * (2026_09_10_090002_add_pickup_location_to_orders_table.php).
     *
     * Company identity — name, phone, email — is UNCHANGED by this: those always
     * come from contactDetailsFor(), even when a branch snapshot exists (the
     * snapshot only ever captured name + formatted address, never phone/email — see
     * that migration). Only the address line and the branch's own name
     * (`location_name`, null when there is no snapshot) are location-aware.
     *
     * Phone/email stay company-wide by product owner decision (2026-09-19): a
     * multi-branch customer calling the number printed next to their branch's
     * address reaches the company's general contact. Location HAS its own
     * `phone`/`email` columns; surfacing them means extending the checkout-time
     * snapshot (migration + backfill), tracked as ClickUp 123k99cvcvw. Never read
     * the live Location row here instead — the snapshot is what the customer was
     * promised.
     *
     * Same 5-key contract as contactDetailsFor() (see that method's own docblock for
     * why raw fields, not a pre-assembled string) plus `location_name`. When a
     * snapshot exists, the whole formatted address is returned in `address_line` and
     * `postal_code`/`city` come back empty — a caller that only renders one address
     * block (customer's own order page, order emails) can keep using
     * `address_line`/`postal_code`/`city` exactly as before with no risk of showing
     * the same line twice. A caller that needs a distinct, clearly labelled branch
     * block ALONGSIDE an unchanged company-identity block (the protocol PDFs) reads
     * `location_name` to decide whether to render that block at all.
     *
     * @return array{address_line: string, postal_code: string, city: string, phone: string, email: string, location_name: ?string}
     */
    public function pickupDetailsFor(Order $order): array
    {
        $contact = $this->contactDetailsFor($order->organization);

        if ($order->pickup_location_name === null) {
            return [...$contact, 'location_name' => null];
        }

        return [
            'address_line' => (string) $order->pickup_location_address,
            'postal_code' => '',
            'city' => '',
            'phone' => $contact['phone'],
            'email' => $contact['email'],
            'location_name' => $order->pickup_location_name,
        ];
    }

    /**
     * Get the email address for closure requests.
     *
     * Falls back to the contact email, then to the platform default.
     */
    public function closureRequestEmail(): string
    {
        $val = $this->get('account.closure_request_email');

        if (! empty($val) && is_string($val)) {
            return $val;
        }

        return $this->contactInformation()['email'] ?? 'kontakt@registro.app';
    }

    /**
     * Get all marketing content settings.
     *
     * @return array<string, mixed>
     */
    public function marketingContent(): array
    {
        return $this->group('marketing');
    }

    // ========================================================================
    // Appearance Helper Methods
    // ========================================================================

    /**
     * Extract and validate file path from various FileUpload formats.
     *
     * Handles: string, numeric array, associative array (UUID keys)
     * Security: validates against path traversal and absolute paths
     */
    private function extractFilePath(mixed $value): ?string
    {
        if (empty($value)) {
            return null;
        }

        $path = null;

        if (is_string($value)) {
            $path = $value;
        } elseif (is_array($value)) {
            // reset() zwraca pierwszy element niezależnie od typu klucza
            $firstValue = reset($value);
            $path = is_string($firstValue) ? $firstValue : null;
        }

        if ($path === null) {
            return null;
        }

        // Security: validate path
        return $this->validateFilePath($path);
    }

    /**
     * Validate file path against security threats.
     */
    private function validateFilePath(string $path): ?string
    {
        // Reject empty paths
        if (empty(trim($path))) {
            return null;
        }

        // Reject absolute paths (Unix and Windows)
        if (str_starts_with($path, '/') || preg_match('/^[a-z]:/i', $path)) {
            return null;
        }

        // Reject path traversal attempts
        if (str_contains($path, '../') || str_contains($path, '..\\')) {
            return null;
        }

        // Reject livewire-tmp paths (not finalized)
        if (str_contains($path, 'livewire-tmp')) {
            return null;
        }

        // Normalize path separators
        $normalized = str_replace('\\', '/', $path);

        // Verify file exists in storage
        if (! Storage::disk('public')->exists($normalized)) {
            return null;
        }

        return $normalized;
    }

    /**
     * Get header logo URL (for navigation), or null if the tenant hasn't
     * configured one. Callers must fall back to a text brand name — never
     * to a bundled asset, which would show a foreign/placeholder brand.
     */
    public function headerLogo(): ?string
    {
        $path = $this->extractFilePath($this->get('appearance.header_logo'));

        if (! $path) {
            return null;
        }

        return Storage::disk('public')->url($path);
    }

    /**
     * Get footer logo URL (for footer), or null if the tenant hasn't
     * configured one. Callers must fall back to a text brand name — never
     * to a bundled asset, which would show a foreign/placeholder brand.
     */
    public function footerLogo(): ?string
    {
        $path = $this->extractFilePath($this->get('appearance.footer_logo'));

        if (! $path) {
            return null;
        }

        return Storage::disk('public')->url($path);
    }

    /**
     * Get the configured application name.
     *
     * Falls back to config('app.name') if no setting exists.
     */
    public function appName(): string
    {
        $name = $this->get('general.app_name');

        if (empty($name) || ! is_string($name)) {
            return config('app.name', 'Registro');
        }

        return $name;
    }

    /**
     * Get logo alt text.
     */
    public function logoAlt(): string
    {
        $alt = $this->get('appearance.logo_alt');

        // Return default if value is null or empty
        if (empty($alt) || ! is_string($alt)) {
            return $this->brandName();
        }

        return $alt;
    }

    /**
     * Get footer column title.
     */
    public function footerColumnTitle(): string
    {
        $title = $this->get('cms.footer_column_title');

        if (empty($title) || ! is_string($title)) {
            return 'Nawigacja';
        }

        return $title;
    }

    // ========================================================================
    // Design Helper Methods
    // ========================================================================

    /**
     * Get the tenant's brand color (hex).
     *
     * Returns the configured brand_color or the default Registro Indigo.
     */
    public function brandColor(): string
    {
        $color = $this->get('design.brand_color', '#6366f1');

        if (empty($color) || ! is_string($color)) {
            return '#6366f1';
        }

        // Validate hex format before returning
        if (! preg_match('/^#[0-9a-fA-F]{3}$|^#[0-9a-fA-F]{6}$/', $color)) {
            return '#6366f1';
        }

        return $color;
    }

    /**
     * Site-wide style of the storefront product tiles; a missing or unknown value is the soft one.
     */
    public function productCardStyle(): ProductCardStyle
    {
        $value = $this->get('appearance.product_card_style');

        return ProductCardStyle::resolve(is_string($value) ? $value : null);
    }

    /**
     * Site-wide layout of the rental category tiles; a missing or unknown value is photo above name.
     */
    public function categoryTileLayout(): CategoryTileLayout
    {
        $value = $this->get('appearance.category_tile_layout');

        return CategoryTileLayout::resolve(is_string($value) ? $value : null);
    }

    /**
     * Get the tenant's configured font family key.
     *
     * Returns one of: inter | system | roboto | poppins | montserrat
     */
    public function fontFamily(): string
    {
        $font = $this->get('design.font_family', 'inter');

        $allowed = ['inter', 'system', 'roboto', 'poppins', 'montserrat'];

        if (! in_array($font, $allowed, true)) {
            return 'inter';
        }

        return $font;
    }

    /**
     * Get the tenant's brand name for public display (header, footer, page
     * titles — anywhere "the app's name" is shown to an end customer).
     *
     * Deliberately does NOT fall back to appName()/general.app_name: that
     * setting is seeded once with organization_id NULL ("Registro" — see
     * SettingSeeder::seedGeneralSettings()), so any tenant who has not
     * explicitly customized it inherits the platform-wide default and shows
     * OUR brand instead of theirs. general.app_name stays reserved for the
     * {{app_name}} placeholder in email/SMS templates — a separate,
     * lower-stakes surface (docs/features/tenant-branding.md) — not fixed
     * here.
     *
     * Chain: explicit override → the tenant's own Organization name (always
     * present, never shared between tenants) → config('app.name') — reached
     * only when no tenant is resolved (root domain), where showing
     * "Registro" is correct.
     */
    public function brandName(): string
    {
        $override = $this->get('design.brand_name_override');

        if (! empty($override) && is_string($override)) {
            return $override;
        }

        $tenant = TenantFeature::currentTenant();

        if ($tenant && ! empty($tenant->name) && is_string($tenant->name)) {
            return $tenant->name;
        }

        return config('app.name', 'Registro');
    }

    /**
     * Check if the tenant wants their logo injected in emails.
     */
    public function useLogoInEmails(): bool
    {
        return (bool) $this->valueOrDefault('design.use_logo_in_emails');
    }

    /**
     * Check if the tenant wants their brand color used in emails.
     */
    public function useColorInEmails(): bool
    {
        return (bool) $this->valueOrDefault('design.use_color_in_emails');
    }

    /**
     * Email-branding fields for an EXPLICITLY given organization — mirrors
     * contactDetailsFor()'s "single accessor, raw fields" shape and the same
     * reason: EmailBrandedLayout wraps a DB-templated body inside
     * EmailService::sendFromTemplate(), which runs in a Horizon queue worker
     * with no ambient tenant to resolve headerLogo()/brandColor()/get() against
     * (see architecture-models.md → "Kolejka nie ma kontekstu żądania"). The
     * notification already has its own Order, so it resolves the organization
     * itself and passes it down explicitly — same pattern as pickupDetailsFor().
     *
     * `logo_url` is null both when the tenant has no logo AND when
     * `design.use_logo_in_emails` is off — callers must fall back to a text
     * brand name, never a bundled asset (frontend-quality.md's logo-fallback
     * rule applies here too). `brand_color` is null when
     * `design.use_color_in_emails` is off — callers choose their own neutral
     * default rather than this method inventing one.
     *
     * @return array{logo_url: ?string, brand_color: ?string, brand_name: string}
     */
    public function emailBrandingFor(?Organization $organization): array
    {
        $logoUrl = null;

        if ((bool) $this->getForOrganization('design.use_logo_in_emails', $organization, self::DEFAULTS['design.use_logo_in_emails'])) {
            $path = $this->extractFilePath($this->getForOrganization('appearance.header_logo', $organization));
            $logoUrl = $path ? Storage::disk('public')->url($path) : null;
        }

        $brandColor = null;

        if ((bool) $this->getForOrganization('design.use_color_in_emails', $organization, self::DEFAULTS['design.use_color_in_emails'])) {
            $color = $this->getForOrganization('design.brand_color', $organization, '#6366f1');
            $brandColor = (is_string($color) && preg_match('/^#[0-9a-fA-F]{3}$|^#[0-9a-fA-F]{6}$/', $color))
                ? $color
                : '#6366f1';
        }

        $override = $this->getForOrganization('design.brand_name_override', $organization);
        $brandName = (! empty($override) && is_string($override))
            ? $override
            : ($organization?->name ?: config('app.name', 'Registro'));

        return [
            'logo_url' => $logoUrl,
            'brand_color' => $brandColor,
            'brand_name' => $brandName,
        ];
    }
}
