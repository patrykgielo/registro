<?php

namespace App\Models;

use App\Enums\ServiceType;
use App\Models\Concerns\HasRentalBehavior;
use App\Models\Concerns\HasTimeSlotBehavior;
use App\Models\Concerns\NormalizesSpecsShape;
use App\Models\Concerns\SyncsRentalPriceWithDailyRate;
use App\Support\Media\CutoutDetector;
use App\Support\Services\ServiceQueryParams;
use App\Traits\BelongsToOrganization;
use App\Traits\NormalizesEmptyJsonToNull;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Service extends Model
{
    use BelongsToOrganization, HasFactory, HasRentalBehavior, HasTimeSlotBehavior, NormalizesEmptyJsonToNull, NormalizesSpecsShape, SyncsRentalPriceWithDailyRate;

    protected $fillable = [
        'organization_id',
        // Existing fields
        'name',
        'description',
        'duration_minutes',
        'price',
        'is_active',
        'sort_order',
        // CMS fields
        'slug',
        'icon',
        'excerpt',
        'body',
        'content',
        'meta_title',
        'meta_description',
        'featured_image',
        'hero_overlay_color',
        'hero_overlay_opacity',
        'published_at',
        // P0 fields
        'price_from',
        'area_served',
        // Conversion optimization fields
        'average_rating',
        'total_reviews',
        'is_popular',
        'booking_count_week',
        'features',
        'metadata',
        // Rental fields
        'service_type',
        'rental_category_id',
        'quantity_total',
        'price_per_day',
        'price_per_hour',
        'price_per_week',
        'price_per_day_long',
        'price_threshold_days',
        'deposit_amount',
        'brand',
        'price_on_request',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'price' => 'decimal:2',
        'price_from' => 'decimal:2',
        'duration_minutes' => 'integer',
        'content' => 'array',
        'hero_overlay_opacity' => 'integer',
        'published_at' => 'datetime',
        // Conversion optimization fields
        'average_rating' => 'decimal:1',
        'total_reviews' => 'integer',
        'is_popular' => 'boolean',
        'booking_count_week' => 'integer',
        'features' => 'array',
        'metadata' => 'array',
        // Rental fields
        'service_type' => ServiceType::class,
        'quantity_total' => 'integer',
        'price_per_day' => 'decimal:2',
        'price_per_hour' => 'decimal:2',
        'price_per_week' => 'decimal:2',
        'price_per_day_long' => 'decimal:2',
        'price_threshold_days' => 'integer',
        'deposit_amount' => 'decimal:2',
        'price_on_request' => 'boolean',
        'featured_image_is_cutout' => 'boolean',
    ];

    /**
     * @return array<int, string>
     */
    protected function normalizeEmptyJsonToNullFields(): array
    {
        return ['content', 'features'];
    }

    /**
     * @return array<int, string>
     */
    protected function normalizeEmptyHtmlToNullFields(): array
    {
        return ['body'];
    }

    // Relationships

    /**
     * @return HasMany<Appointment, $this>
     */
    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    /**
     * Get the staff members that can perform this service.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    public function staff()
    {
        return $this->belongsToMany(User::class, 'service_staff', 'service_id', 'user_id')
            ->withTimestamps();
    }

    /**
     * Alias for staff() to support Filament's AttachAction.
     * Filament expects inverse relationships to use the plural model name (users),
     * but our business logic uses staff() for clarity.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    public function users()
    {
        return $this->staff();
    }

    /**
     * @return BelongsTo<RentalCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(RentalCategory::class, 'rental_category_id');
    }

    /**
     * THE public address of this item - every place that links to a product page calls this and
     * nothing else builds one (offer phase 3, D2-D5):
     *
     *  - rental item with a category  -> /wypozyczalnia/{kategoria}/{produkt}
     *  - rental item without one      -> /wypozyczalnia/produkt/{produkt}
     *  - time-slot service            -> /uslugi/{slug}
     *
     * The decision follows the item's OWN `service_type`, not the tenant's `booking_type`, so a mixed
     * tenant gets the right shape per row. The other shape answers 404 (no redirects, D3).
     *
     * Reads the `category` relation: callers that render several items MUST eager-load it
     * (`->with('category')`), otherwise this is one query per rental item. A time-slot item never
     * touches the relation. `$absolute = false` gives the path only (links stored in the menu).
     */
    public function publicUrl(bool $absolute = true): string
    {
        // A row without a slug (the column is nullable) must not throw on a list page: the id is what the
        // old card fell back to. That address is a 404 (routes bind by slug), but the page still renders.
        $slug = $this->slug ?? $this->id;

        if ($this->service_type?->isRental()) {
            $category = $this->publicCategory();

            if ($category !== null) {
                return route('rental.product', ['category' => $category->slug, 'service' => $slug], $absolute);
            }

            return route('rental.product.uncategorised', ['service' => $slug], $absolute);
        }

        return route('service.show', ['service' => $slug], $absolute);
    }

    /**
     * The category that is part of this rental item's PUBLIC address and breadcrumb - or null when it
     * has none, or when the one it points at does not resolve for THIS tenant (legacy row written
     * before the model guard existed, or by a path that skips model events). The single decision shared
     * by {@see self::publicUrl()}, ServiceBreadcrumbs and the uncategorised product route, so the URL a
     * page links to is always the URL that page answers at.
     *
     * Reads the `category` relation (eager-load it for lists). The organization check also covers an
     * UNSCOPED eager load (LinkResolver / SitemapBuilder load without the tenant scope).
     */
    public function publicCategory(): ?RentalCategory
    {
        if (! $this->service_type?->isRental() || $this->rental_category_id === null) {
            return null;
        }

        $category = $this->category;

        return $category !== null && (int) $category->organization_id === (int) $this->organization_id
            ? $category
            : null;
    }

    /**
     * @return HasMany<Rental, $this>
     */
    public function rentals(): HasMany
    {
        return $this->hasMany(Rental::class);
    }

    /**
     * Faza 2 (app/docs/features/lokalizacje/model-danych.md) — per-location
     * stock anchors. See recalculateQuantityTotal() for how this relates to
     * quantity_total.
     *
     * @return HasMany<ServiceLocationStock, $this>
     */
    public function locationStocks(): HasMany
    {
        return $this->hasMany(ServiceLocationStock::class);
    }

    /**
     * Faza 3 (app/docs/features/lokalizacje/model-danych.md) — physical
     * egzemplarze of this service. See App\Observers\ServiceUnitObserver for
     * how these keep locationStocks()'s quantities (and, through them,
     * quantity_total) in sync.
     *
     * @return HasMany<ServiceUnit, $this>
     */
    public function serviceUnits(): HasMany
    {
        return $this->hasMany(ServiceUnit::class);
    }

    /**
     * Promotions covering this product (offer phase 1: marks products, carries no price).
     * The pivot has no organization_id - see the migration for how tenant integrity is kept.
     *
     * @return BelongsToMany<Promotion, $this>
     */
    public function promotions(): BelongsToMany
    {
        return $this->belongsToMany(Promotion::class, 'promotion_service');
    }

    // Scopes

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered($query)
    {
        return $query->orderBy('sort_order');
    }

    /**
     * Scope: Published services only (published_at not null and in the past)
     */
    public function scopePublished($query)
    {
        return $query->whereNotNull('published_at')
            ->where('published_at', '<=', now());
    }

    /**
     * Scope: Draft services (published_at is null)
     */
    public function scopeDraft($query)
    {
        return $query->whereNull('published_at');
    }

    /**
     * Scope: what the public site may show. Single definition shared by the
     * services listing, the sitemap and the "Siatka treści" block:
     * is_active AND (time_slot only once published | item_rental needs nothing more).
     */
    public function scopeVisibleOnSite($query)
    {
        return $query->active()->where(function ($visible) {
            $visible->where(function ($q) {
                $q->bookable()->published();
            })->orWhere(function ($q) {
                $q->rentable();
            });
        });
    }

    /**
     * Scope: the seller's own "Polecane" pick (`is_popular`).
     */
    public function scopeFeatured($query)
    {
        return $query->where('services.is_popular', true);
    }

    /**
     * Scope: covered by at least one promotion that is switched on and inside its dates.
     * The tenant is explicit on the promotion side: this scope is also used outside HTTP, where the
     * model's global tenant scope does nothing.
     */
    public function scopeOnPromotion($query, int $organizationId)
    {
        return $query->whereHas('promotions', fn ($promotion) => $promotion
            ->where('promotions.organization_id', $organizationId)
            ->activeAndValid());
    }

    /**
     * Scope: Services that are rentable items (service_type = item_rental)
     */
    public function scopeRentable($query)
    {
        return $query->where('service_type', ServiceType::ItemRental->value);
    }

    /**
     * Scope: Services that are bookable by time slot (service_type = time_slot)
     */
    public function scopeBookable($query)
    {
        return $query->where('service_type', ServiceType::TimeSlot->value);
    }

    /**
     * Scope: Filter by ServiceQueryParams — WP_Query equivalent for services.
     * Composes with existing scopes; caller must chain ->get() or ->paginate().
     *
     * @deprecated Not used anywhere and not safe for the public site: it gates on active() instead of
     *             visibleOnSite() (it would list unpublished time_slot services) and orders by
     *             `price_per_day, price`, which mixes the two service types. The automatic "Siatka
     *             treści" block uses App\Support\ContentGrid\ServiceGridQuery. Kept only because
     *             ServiceScopeFilterByTest pins it; delete both together.
     */
    public function scopeFilterBy(Builder $query, ServiceQueryParams $params): Builder
    {
        return $query
            ->active()
            ->when($params->type, fn ($q) => $q->where('service_type', $params->type))
            ->when($params->category, fn ($q) => $q->whereHas('category', fn ($c) => $c->where('slug', $params->category)))
            ->when($params->featured !== null, fn ($q) => $q->where('is_popular', $params->featured))
            ->when($params->exclude, fn ($q) => $q->whereNotIn('id', $params->exclude))
            ->when($params->orderBy === 'price_asc', fn ($q) => $q->orderBy('price_per_day')->orderBy('price'))
            ->when($params->orderBy === 'price_desc', fn ($q) => $q->orderByDesc('price_per_day')->orderByDesc('price'))
            ->when($params->orderBy === 'newest', fn ($q) => $q->latest())
            ->when($params->orderBy === 'sort_order', fn ($q) => $q->ordered())
            ->when(
                ! in_array($params->orderBy, ['price_asc', 'price_desc', 'newest', 'sort_order'], true),
                fn ($q) => $q->ordered()
            )
            ->when($params->limit > 0, fn ($q) => $q->limit($params->limit));
    }

    // Boot

    /**
     * Boot method for model events
     */
    protected static function booted(): void
    {
        static::creating(function ($service) {
            // Auto-generate slug from name if not provided
            if (empty($service->slug) && ! empty($service->name)) {
                $service->slug = Str::slug($service->name);
            }
        });

        // Cross-tenant guard on CREATE as well as update (a category id of another organization would put
        // that organization's slug into this tenant's public address). Registered here, after the
        // BelongsToOrganization trait's own `creating` hook, so `organization_id` is already assigned.
        static::creating(fn (Service $service) => self::assertCategoryBelongsToOrganization($service));

        // The tile never reads the file: judge the photo once, when it changes (null when removed).
        static::saving(function (Service $service) {
            if ($service->isDirty('featured_image') && ! $service->isDirty('featured_image_is_cutout')) {
                $service->featured_image_is_cutout = app(CutoutDetector::class)->detect($service->featured_image);
            }
        });

        static::updating(function (Service $service) {
            // service_type is immutable after creation
            if ($service->isDirty('service_type')) {
                $service->service_type = $service->getOriginal('service_type');
            }

            self::assertCategoryBelongsToOrganization($service);
        });
    }

    /** Cross-tenant guard: the rental category must belong to the same organization as the item. */
    private static function assertCategoryBelongsToOrganization(Service $service): void
    {
        if (! $service->isDirty('rental_category_id') || ! $service->rental_category_id || ! $service->organization_id) {
            return;
        }

        $category = RentalCategory::withoutGlobalScope('organization')->find($service->rental_category_id);

        if ($category && (int) $category->organization_id !== (int) $service->organization_id) {
            throw new \InvalidArgumentException('Rental category does not belong to this organization.');
        }
    }

    // Route model binding

    /**
     * Get the route key name for Laravel route model binding
     */
    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    // Methods

    /**
     * Product tile: the most rows it shows (deposit aside). One number for the tile, the admin form's
     * `features` limit, the importer, and the cap on starred spec rows (`metadata.specs[].highlight`).
     */
    public const TILE_POINTS_LIMIT = 4;

    /**
     * The smallest rate the panel and the importer accept: the daily price (except "price on request", which may
     * keep 0) and the optional weekly and long-rental rates, where "no such rate" is an empty field.
     */
    public const MIN_RATE = 0.01;

    /**
     * THE definition of what a customer can put in a cart and order: a rental item that is active, is not
     * "price on request" and has a daily price above zero. CartService checks it on the row it has just locked;
     * any new way into a cart or an order must use this method - a button hidden on a page guards nothing.
     */
    public function isOrderableOnline(): bool
    {
        return (bool) $this->service_type?->isRental()
            && (bool) $this->is_active
            && ! $this->isRentalPriceOnRequest()
            && (float) $this->price_per_day > 0;
    }

    /**
     * The reduced daily rate past `price_threshold_days`, or null when the product has none. Zero, a negative value
     * or a missing threshold mean "none". Never test the column itself: the decimal:2 cast hands back "0.00",
     * which PHP treats as true.
     */
    public function longDailyRate(): ?float
    {
        $rate = (float) $this->price_per_day_long;

        return $rate > 0 && (int) $this->price_threshold_days > 0 ? $rate : null;
    }

    /** The weekly rate, or null when the product has none (zero and below included, as above). */
    public function weeklyRate(): ?float
    {
        $rate = (float) $this->price_per_week;

        return $rate > 0 ? $rate : null;
    }

    /**
     * Check if the service is published (published_at in the past)
     */
    public function isPublished(): bool
    {
        return $this->published_at && $this->published_at->isPast();
    }

    /**
     * quantity_total is a MIRROR of SUM(service_location_stocks.quantity)
     * (model-danych.md, kontrakt-dostepnosci.md Zasada 2) —
     * getAvailableQuantity() still reads quantity_total literally when
     * $locationId is null (Faza 4 hasn't wired the location dimension into
     * RentalAvailabilityService yet), so keeping this column accurate is
     * what makes every location-stock edit actually visible today.
     *
     * Caller's responsibility (kontrakt-dostepnosci.md Zasada 4): this
     * method does not lock anything itself — call it only inside a
     * transaction that has ALREADY acquired whatever lock ITS OWN
     * concurrency guarantee needs. Faza 2's two callers
     * (App\Actions\Inventory\RouteQuantityFieldToPrimaryLocationStock,
     * LocationStocksRelationManager's inline quantity edit) are both
     * admin-panel writes, not the checkout hot path Zasada 4's locking
     * discipline defends — a future Faza 4 write-path caller will need to
     * take Service::lockForUpdate() first.
     *
     * Uses DB::table(), not save() or even Eloquent's own query builder,
     * deliberately: Service has no Auditable trait (quantity_total edits
     * were never audited even through the ordinary Filament form save,
     * before this method existed), and a genuinely raw UPDATE skips both
     * booted()'s updating() hook (the immutable service_type guard, the
     * cross-tenant rental_category check — neither of which quantity_total
     * touches, so nothing is lost) AND the automatic `updated_at` bump
     * Eloquent's query builder would otherwise still apply even without
     * save() — this column is a derived mirror, not something the model was
     * substantively "updated" by from a user's point of view.
     */
    public function recalculateQuantityTotal(): void
    {
        $sum = (int) ServiceLocationStock::withoutGlobalScope('organization')
            ->where('service_id', $this->id)
            ->sum('quantity');

        DB::table($this->getTable())->where($this->getKeyName(), $this->id)->update(['quantity_total' => $sum]);
        $this->quantity_total = $sum;
    }

    // Accessors

    public function getFormattedDurationAttribute(): ?string
    {
        $totalMinutes = $this->duration_minutes;

        if ($totalMinutes === null) {
            return null;
        }

        $days = (int) floor($totalMinutes / 1440);
        $remainingAfterDays = $totalMinutes % 1440;
        $hours = (int) floor($remainingAfterDays / 60);
        $minutes = $remainingAfterDays % 60;

        $parts = [];

        if ($days > 0) {
            $parts[] = trans_choice('common.days', $days);
        }

        if ($hours > 0) {
            $parts[] = __('services.duration.hours', ['count' => $hours]);
        }

        if ($minutes > 0) {
            $parts[] = __('services.duration.minutes', ['count' => $minutes]);
        }

        return ! empty($parts) ? implode(', ', $parts) : __('services.duration.minutes', ['count' => 0]);
    }

    /**
     * Alias for formatted_duration (used in Blade templates)
     */
    public function getDurationDisplayAttribute(): ?string
    {
        return $this->formatted_duration;
    }

    /**
     * Formatted rental price summary for display (item_rental services).
     */
    public function getFormattedRentalPriceAttribute(): ?string
    {
        if ($this->price_per_day === null) {
            return null;
        }

        $price = __('services.price.per_day', ['amount' => number_format((float) $this->price_per_day, 2, ',', ' ')]);

        if ($this->price_per_hour) {
            $price .= ' | '.__('services.price.per_hour', ['amount' => number_format((float) $this->price_per_hour, 2, ',', ' ')]);
        }

        $weeklyRate = $this->weeklyRate();

        if ($weeklyRate !== null) {
            $price .= ' | '.__('services.price.per_week', ['amount' => number_format($weeklyRate, 2, ',', ' ')]);
        }

        return $price;
    }
}
