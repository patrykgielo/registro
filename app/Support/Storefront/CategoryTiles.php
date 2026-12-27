<?php

declare(strict_types=1);

namespace App\Support\Storefront;

use App\Enums\CategoryTileLayout;
use App\Enums\ServiceType;
use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Support\ContentGrid\ServiceGridCriteria;
use App\Support\ContentGrid\ServiceGridQuery;
use App\Support\Heroicons;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * The category tiles of one tenant, in at most three queries however many categories there are:
 * the categories, one count-and-price aggregate, and (when a tile needs it) one fallback photo per category.
 *
 * Products are those of {@see ServiceGridQuery::base()} - what the public site may show. A category without
 * any is left out: its tile would lead to an empty page.
 */
final class CategoryTiles
{
    /**
     * @param  array<mixed>|null  $onlyIds  only these categories, in this order (see activeCategories())
     * @return Collection<int, CategoryTileData> in the order of $onlyIds, without it of the panel's category list
     */
    public static function forTenant(?Organization $organization, CategoryTileLayout $layout = CategoryTileLayout::Photo, ?array $onlyIds = null): Collection
    {
        if ($organization === null) {
            return collect();
        }

        $categories = self::activeCategories($organization, $onlyIds);

        if ($categories->isEmpty()) {
            return collect();
        }

        $rate = ProductCardData::DAILY_RATE_SQL;
        $stats = self::products($organization)
            ->whereIn('services.rental_category_id', $categories->pluck('id')->all())
            ->toBase()
            ->groupBy('services.rental_category_id')
            ->selectRaw("services.rental_category_id as category_id, COUNT(*) as cnt, MIN({$rate}) as min_rate")
            ->get()
            ->keyBy('category_id');

        $categories = $categories->filter(fn (RentalCategory $category): bool => $stats->has($category->id))->values();
        $withPhotos = $layout !== CategoryTileLayout::Icon;
        $fallbacks = $withPhotos
            ? self::fallbackPhotos($organization, $categories->filter(fn (RentalCategory $c): bool => blank($c->image))->pluck('id')->all())
            : collect();

        return $categories->map(function (RentalCategory $category) use ($stats, $fallbacks, $withPhotos): CategoryTileData {
            $stat = $stats->get($category->id);
            $photo = null;
            $cutout = false;

            if ($withPhotos && filled($category->image)) {
                [$photo, $cutout] = [$category->image, $category->image_is_cutout === true];
            } elseif (($fallback = $fallbacks->get($category->id)) !== null) {
                [$photo, $cutout] = [$fallback->featured_image, (bool) $fallback->featured_image_is_cutout];
            }

            return new CategoryTileData(
                id: (int) $category->id,
                url: route('rental.category', $category->slug),
                name: (string) $category->name,
                count: (int) $stat->cnt,
                minPrice: $stat->min_rate === null ? null : Money::format((float) $stat->min_rate),
                photoUrl: $photo === null ? null : asset('storage/'.$photo),
                photoIsCutout: $cutout,
                iconComponent: Heroicons::component($category->icon, 'o'),
            );
        });
    }

    /** How many tiles {@see forTenant()} would give, in one query, for a page that does not show them. */
    public static function count(?Organization $organization): int
    {
        if ($organization === null) {
            return 0;
        }

        return self::categories($organization)
            ->whereIn('id', self::products($organization)->select('services.rental_category_id')->toBase())
            ->count();
    }

    /**
     * The tenant's active categories in the order of the panel's list, or - with $onlyIds - those of them that
     * are named, in the order they are named. Ids of other tenants, disabled or deleted categories, repeats and
     * values that are not ids are ignored.
     *
     * @param  array<mixed>|null  $onlyIds
     * @return EloquentCollection<int, RentalCategory>
     */
    public static function activeCategories(Organization $organization, ?array $onlyIds = null): EloquentCollection
    {
        $picked = $onlyIds === null ? null : ServiceGridCriteria::fromBlockData(['category_ids' => $onlyIds])->categoryIds;

        $categories = self::categories($organization)
            ->when($picked !== null, fn (Builder $query) => $query->whereIn('id', $picked))
            ->ordered()
            ->orderBy('id')
            // organization_id: Service::publicCategory() compares it to build the product's address.
            ->get(['id', 'organization_id', 'name', 'slug', 'icon', 'image', 'image_is_cutout', 'is_active']);

        return $picked === null
            ? $categories
            : $categories->sortBy(fn (RentalCategory $category) => array_search((int) $category->id, $picked, true))->values();
    }

    /** @return Builder<RentalCategory> */
    private static function categories(Organization $organization): Builder
    {
        return RentalCategory::query()
            ->where('organization_id', $organization->id)
            // A name of symbols only leaves an empty slug: no address to link to.
            ->where('slug', '!=', '')
            ->active();
    }

    /** @return Builder<Service> */
    private static function products(Organization $organization): Builder
    {
        return ServiceGridQuery::base($organization)
            ->where('services.service_type', ServiceType::ItemRental->value);
    }

    /**
     * The first product photo of each category, in the order of the product list.
     *
     * @param  array<int, int>  $categoryIds
     * @return Collection<int|string, \stdClass> keyed by category id
     */
    private static function fallbackPhotos(Organization $organization, array $categoryIds): Collection
    {
        if ($categoryIds === []) {
            return collect();
        }

        // One row per category, however many products have a photo (window function: MySQL 8, SQLite).
        $ranked = self::products($organization)
            ->whereIn('services.rental_category_id', $categoryIds)
            ->whereNotNull('services.featured_image')
            ->where('services.featured_image', '!=', '')
            ->toBase()
            ->select(['services.rental_category_id', 'services.featured_image', 'services.featured_image_is_cutout'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY services.rental_category_id ORDER BY services.sort_order, services.id) AS photo_rank');

        return $ranked->newQuery()
            ->fromSub($ranked, 'ranked')
            ->where('photo_rank', 1)
            ->get()
            ->keyBy('rental_category_id');
    }
}
