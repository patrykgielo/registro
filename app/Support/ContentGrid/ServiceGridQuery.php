<?php

declare(strict_types=1);

namespace App\Support\ContentGrid;

use App\Enums\ServiceType;
use App\Models\Organization;
use App\Models\Service;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The products a "Siatka treści" block in automatic mode shows.
 *
 * Contract, in one place:
 *  - Base is ALWAYS `Service::visibleOnSite()` - the same gate as the manual picker, the sitemap and
 *    the /uslugi listing - so an automatic block can never show what the public routes would 404.
 *  - Tenant isolation is EXPLICIT (`services.organization_id`, and the same on every raw subquery):
 *    BelongsToOrganization does nothing in console / queue and does not reach `DB::table()`.
 *  - No resolved tenant -> empty (fail closed).
 *  - Every filter is a named step ({@see filterSteps()}); the editor diagnostics counts product
 *    numbers by applying the SAME steps one by one, so what the editor says and what the page renders
 *    cannot drift apart.
 *  - Portable SQL: runs on MySQL 8 and SQLite (tests) - no FIELD(), no NULLS LAST, no boolean literals.
 *    Prices are compared as integer cents because a bound decimal string would be compared as TEXT
 *    against a CASE expression on SQLite.
 */
final class ServiceGridQuery
{
    /**
     * Price a customer sees on the tile: a rental's daily rate, otherwise "from" or the plain price.
     * Zero means "no price" (owner decision 2026-11-22), hence the NULLIFs. `price_per_day` is read
     * directly - `price` mirrors it for rentals, but not every row has been backfilled.
     */
    public const EFFECTIVE_PRICE_SQL = "NULLIF(CASE WHEN services.service_type = 'item_rental' THEN services.price_per_day ELSE COALESCE(NULLIF(services.price_from, 0), NULLIF(services.price, 0)) END, 0)";

    /**
     * When a product became "new": time_slot services get `published_at` at publication (a draft made
     * a month ago and published yesterday is new), rentals fall back to `created_at`.
     */
    public const NEWNESS_SQL = 'COALESCE(services.published_at, services.created_at)';

    /** Orders and bookings older than this do not count towards "najczęściej zamawiane". */
    public const POPULARITY_WINDOW_DAYS = 90;

    /** "Real" order statuses: not pending_payment (unpaid), not cancelled / refunded. */
    public const POPULAR_ORDER_STATUSES = ['paid', 'confirmed', 'in_progress', 'completed'];

    public const POPULAR_APPOINTMENT_STATUSES = ['confirmed', 'completed'];

    /**
     * What the public site may show for this tenant (no filters yet).
     *
     * @return Builder<Service>
     */
    public static function base(Organization $organization): Builder
    {
        return Service::query()
            ->visibleOnSite()
            ->where('services.organization_id', $organization->id);
    }

    /**
     * Same tenant, WITHOUT the visibility gate - only for the editor's "N products match but are
     * inactive or drafts" hint. Never used to render.
     *
     * @return Builder<Service>
     */
    public static function withHidden(Organization $organization): Builder
    {
        return Service::query()->where('services.organization_id', $organization->id);
    }

    /**
     * Visible products passing every filter, in no particular order.
     *
     * @return Builder<Service>
     */
    public static function filtered(ServiceGridCriteria $criteria, Organization $organization): Builder
    {
        $query = self::base($organization);

        foreach (self::filterSteps($criteria, $organization) as $step) {
            $step($query);
        }

        return $query;
    }

    /**
     * Filtered AND ordered, without the limit (the diagnostics counts "matching" before it).
     *
     * @return Builder<Service>
     */
    public static function builder(ServiceGridCriteria $criteria, Organization $organization): Builder
    {
        $query = self::filtered($criteria, $organization);

        self::applySort($query, $criteria, $organization);

        return $query;
    }

    /**
     * @return Collection<int, Service>
     */
    public static function resolve(ServiceGridCriteria $criteria, ?Organization $organization): Collection
    {
        if ($organization === null) {
            return new Collection;
        }

        // `category`: a rental tile links to /wypozyczalnia/{kategoria}/{produkt} (Service::publicUrl()).
        return self::builder($criteria, $organization)->with('category')->limit($criteria->limit)->get();
    }

    /**
     * The active filters, in the order the editor's funnel reports them. Only criteria that are
     * actually set produce a step. Each closure mutates the builder it is handed.
     *
     * @return array<string, Closure(Builder<Service>): void>
     */
    public static function filterSteps(ServiceGridCriteria $criteria, Organization $organization): array
    {
        $steps = [];

        // Categories exist only for rentals; the editor hides the field for other tenants, so a stale
        // stored value must not filter anything there.
        if ($criteria->categoryIds !== [] && $organization->supportsRentals()) {
            $steps['categories'] = fn (Builder $q) => $q->whereIn('services.rental_category_id', $criteria->categoryIds);
        }

        if ($criteria->hasPriceBound()) {
            $steps['price'] = fn (Builder $q) => self::applyPrice($q, $criteria);
        }

        if ($criteria->onlyNew) {
            $steps['new'] = fn (Builder $q) => $q
                ->whereRaw(self::NEWNESS_SQL.' >= ?', [now()->subDays($criteria->newDays)])
                ->whereRaw(self::NEWNESS_SQL.' <= ?', [now()]);
        }

        if ($criteria->onlyPromo) {
            $steps['promo'] = fn (Builder $q) => $q->onPromotion($organization->id);
        }

        if ($criteria->onlyFeatured) {
            $steps['featured'] = fn (Builder $q) => $q->featured();
        }

        if ($criteria->onlyInStock) {
            // Cheap, query-level version: the stock mirror, NOT reservations for dates.
            $steps['stock'] = fn (Builder $q) => $q->whereRaw(
                '(services.service_type = ? OR services.quantity_total > 0)',
                [ServiceType::TimeSlot->value]
            );
        }

        return $steps;
    }

    /**
     * Any price bound set: products without a price ("cena na zapytanie", NULL, 0) are out - they
     * cannot be "between 50 and 100 zl". Bounds are inclusive.
     *
     * @param  Builder<Service>  $query
     */
    private static function applyPrice(Builder $query, ServiceGridCriteria $criteria): void
    {
        $query->where('services.price_on_request', false)
            ->whereRaw('('.self::EFFECTIVE_PRICE_SQL.') IS NOT NULL');

        if ($criteria->priceMin !== null) {
            $query->whereRaw('ROUND(('.self::EFFECTIVE_PRICE_SQL.') * 100) >= ?', [self::cents($criteria->priceMin)]);
        }

        if ($criteria->priceMax !== null) {
            $query->whereRaw('ROUND(('.self::EFFECTIVE_PRICE_SQL.') * 100) <= ?', [self::cents($criteria->priceMax)]);
        }
    }

    /**
     * Every ordering ends in a unique key: MySQL and SQLite break ties differently, and a block that
     * reshuffles between page loads is a bug the owner would report as "random".
     *
     * @param  Builder<Service>  $query
     */
    private static function applySort(Builder $query, ServiceGridCriteria $criteria, Organization $organization): void
    {
        match ($criteria->sort) {
            ServiceGridCriteria::SORT_NEWEST => $query
                ->orderByRaw(self::NEWNESS_SQL.' DESC')
                ->orderByDesc('services.id'),

            ServiceGridCriteria::SORT_PRICE_ASC => self::applyPriceOrder($query, 'ASC'),

            ServiceGridCriteria::SORT_PRICE_DESC => self::applyPriceOrder($query, 'DESC'),

            ServiceGridCriteria::SORT_POPULAR => self::applyPopularity($query, $organization),

            default => $query->orderBy('services.sort_order')->orderBy('services.id'),
        };
    }

    /**
     * Products without a shown price ("cena na zapytanie", NULL, 0) go LAST in both directions (no
     * NULLS LAST in MySQL) and keep the panel order among themselves. A price on request product may
     * have a stored price: it must not take part in the ordering, or the position would reveal it.
     *
     * @param  Builder<Service>  $query
     * @param  'ASC'|'DESC'  $direction
     */
    private static function applyPriceOrder(Builder $query, string $direction): void
    {
        $noPrice = '('.self::EFFECTIVE_PRICE_SQL.' IS NULL OR services.price_on_request = 1)';

        $query
            ->orderByRaw($noPrice.' ASC')
            ->orderByRaw('CASE WHEN '.$noPrice.' THEN NULL ELSE '.self::EFFECTIVE_PRICE_SQL.' END '.$direction)
            ->orderByRaw('CASE WHEN '.$noPrice.' THEN services.sort_order ELSE 0 END ASC')
            ->orderBy('services.id');
    }

    /**
     * Joins the two demand counters and orders by them. The aggregation lives in the sub-queries, so
     * the outer query has no GROUP BY (ONLY_FULL_GROUP_BY safe). No demand anywhere = all zeros = the
     * manual order, without a branch in the code.
     *
     * @param  Builder<Service>  $query
     */
    private static function applyPopularity(Builder $query, Organization $organization): void
    {
        self::joinPopularity($query, $organization);

        $query->select('services.*')
            ->orderByRaw('(COALESCE(pop_orders.cnt, 0) + COALESCE(pop_appointments.cnt, 0)) DESC')
            ->orderBy('services.sort_order')
            ->orderBy('services.id');
    }

    /**
     * Adds `pop_orders.cnt` (DISTINCT orders - not pieces: one customer taking 10 units is one demand
     * signal, not ten) and `pop_appointments.cnt` to a Service query. Both sub-queries carry their own
     * `organization_id`: raw `DB::table()` sub-queries do not inherit the model's tenant scope.
     *
     * @param  Builder<Service>  $query
     */
    public static function joinPopularity(Builder $query, Organization $organization): void
    {
        $since = now()->subDays(self::POPULARITY_WINDOW_DAYS);

        $orders = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.organization_id', $organization->id)
            ->whereIn('orders.status', self::POPULAR_ORDER_STATUSES)
            ->where('orders.created_at', '>=', $since)
            ->groupBy('order_items.service_id')
            ->select('order_items.service_id', DB::raw('COUNT(DISTINCT orders.id) as cnt'));

        $appointments = DB::table('appointments')
            ->where('appointments.organization_id', $organization->id)
            ->whereIn('appointments.status', self::POPULAR_APPOINTMENT_STATUSES)
            ->where('appointments.created_at', '>=', $since)
            ->groupBy('appointments.service_id')
            ->select('appointments.service_id', DB::raw('COUNT(*) as cnt'));

        $query
            ->leftJoinSub($orders, 'pop_orders', 'pop_orders.service_id', '=', 'services.id')
            ->leftJoinSub($appointments, 'pop_appointments', 'pop_appointments.service_id', '=', 'services.id');
    }

    private static function cents(float $amount): int
    {
        return (int) round($amount * 100);
    }
}
