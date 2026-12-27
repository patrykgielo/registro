<?php

declare(strict_types=1);

namespace App\Observers;

use App\Models\Page;
use App\Models\PortfolioItem;
use App\Models\Post;
use App\Models\RentalCategory;
use App\Models\Service;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Shared observer for the models aggregated into SitemapBuilder's per-tenant
 * sitemap. Registered on Post, PortfolioItem, Page, Service and RentalCategory
 * (AppServiceProvider) so publishing/unpublishing/deleting content invalidates
 * the cached sitemap within the same request, instead of waiting up to an hour
 * for SitemapController's Cache::remember TTL to expire.
 *
 * A rental product's URL contains its category's slug (Service::publicUrl()), so a
 * category rename / (de)activation moves URLs of products that were not saved. Service and
 * RentalCategory are saved often for reasons the sitemap does not show (stock, sort order, a
 * catalogue import saves hundreds), so for those two only the attributes that decide a
 * listed URL or its presence clear the cache - the same idea as LinkTargetObserver.
 */
class SitemapCacheObserver
{
    /** @var array<class-string<Model>, array<int, string>> */
    private const WATCHED = [
        Service::class => ['slug', 'is_active', 'published_at', 'rental_category_id', 'service_type'],
        RentalCategory::class => ['slug', 'is_active'],
    ];

    public function saved(Post|PortfolioItem|Page|Service|RentalCategory $model): void
    {
        $watched = self::WATCHED[$model::class] ?? null;

        if ($watched === null || $model->wasChanged($watched)) {
            $this->forget($model);
        }
    }

    /** A new product / category is a new sitemap entry (`wasChanged()` is not filled by an insert). */
    public function created(Post|PortfolioItem|Page|Service|RentalCategory $model): void
    {
        $this->forget($model);
    }

    public function deleted(Post|PortfolioItem|Page|Service|RentalCategory $model): void
    {
        $this->forget($model);
    }

    private function forget(Post|PortfolioItem|Page|Service|RentalCategory $model): void
    {
        if ($model->organization_id) {
            Cache::forget("sitemap:{$model->organization_id}");
        }
    }
}
