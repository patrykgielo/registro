<?php

declare(strict_types=1);

namespace App\Support\Seo;

use App\Models\Category;
use App\Models\Organization;
use App\Models\Page;
use App\Models\PortfolioItem;
use App\Models\Post;
use App\Models\Promotion;
use App\Models\RentalCategory;
use App\Models\Service;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use SimpleXMLElement;

/**
 * Builds the `<urlset>` sitemap XML for a single tenant.
 *
 * Every query is explicitly filtered by `organization_id` on top of the
 * model's own BelongsToOrganization global scope — defense in depth, since
 * this builder could plausibly run outside a per-request tenant context
 * (e.g. a future console command looping over tenants) where the scope's
 * TenantFeature::currentTenant() resolution can't be relied upon.
 */
class SitemapBuilder
{
    public function build(Organization $tenant): string
    {
        $urlset = new SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"></urlset>'
        );

        $this->addPages($urlset, $tenant);
        $this->addPosts($urlset, $tenant);
        $this->addPortfolioItems($urlset, $tenant);
        $this->addServicesIndex($urlset, $tenant);
        $this->addServices($urlset, $tenant);
        $this->addRentalIndex($urlset, $tenant);
        $this->addRentalCategories($urlset, $tenant);
        $this->addPromotions($urlset, $tenant);

        return (string) $urlset->asXML();
    }

    private function addPages(SimpleXMLElement $urlset, Organization $tenant): void
    {
        Page::where('organization_id', $tenant->id)
            ->published()
            ->get()
            ->each(fn (Page $page) => $this->addUrl($urlset, $page->url, $page->updated_at));
    }

    private function addPosts(SimpleXMLElement $urlset, Organization $tenant): void
    {
        $posts = Post::where('organization_id', $tenant->id)
            ->published()
            ->get();

        $posts->each(
            fn (Post $post) => $this->addUrl($urlset, route('post.show', $post->slug), $post->updated_at)
        );

        $this->addCategoryArchives($urlset, $tenant, $posts->pluck('category_id'), 'post.category');
    }

    private function addPortfolioItems(SimpleXMLElement $urlset, Organization $tenant): void
    {
        $items = PortfolioItem::where('organization_id', $tenant->id)
            ->published()
            ->get();

        $items->each(
            fn (PortfolioItem $item) => $this->addUrl($urlset, route('portfolio.show', $item->slug), $item->updated_at)
        );

        $this->addCategoryArchives($urlset, $tenant, $items->pluck('category_id'), 'portfolio.category');
    }

    private function addServices(SimpleXMLElement $urlset, Organization $tenant): void
    {
        // `category` is part of a rental item's address (Service::publicUrl()); loaded in one query,
        // with the tenant spelled out - the sitemap must not depend on an ambient tenant for it.
        Service::where('organization_id', $tenant->id)
            ->visibleOnSite()
            ->with(['category' => fn ($category) => $category
                ->withoutGlobalScope('organization')
                ->where('rental_categories.organization_id', $tenant->id)])
            ->get()
            ->each(
                fn (Service $service) => $this->addUrl($urlset, $service->publicUrl(), $service->updated_at)
            );
    }

    /**
     * `/uslugi` listing: only when at least one product is visible on it.
     * lastmod = the newest product update (the listing changes when one does).
     */
    private function addServicesIndex(SimpleXMLElement $urlset, Organization $tenant): void
    {
        $lastUpdate = Service::where('organization_id', $tenant->id)
            ->visibleOnSite()
            ->max('updated_at');

        if ($lastUpdate === null) {
            return;
        }

        $this->addUrl($urlset, route('services.index'), Carbon::parse($lastUpdate));
    }

    /**
     * `/wypozyczalnia` catalogue: rental tenants (item_rental / both) with at
     * least one active rentable product.
     */
    private function addRentalIndex(SimpleXMLElement $urlset, Organization $tenant): void
    {
        if (! $tenant->supportsRentals()) {
            return;
        }

        $lastUpdate = Service::where('organization_id', $tenant->id)
            ->rentable()
            ->active()
            ->max('updated_at');

        if ($lastUpdate === null) {
            return;
        }

        $this->addUrl($urlset, route('rental.index'), Carbon::parse($lastUpdate));
    }

    /**
     * Active rental categories that hold at least one active product
     * (`showCategory` 404s an inactive category; an empty one is a thin page).
     *
     * lastmod = the later of: the category was edited, its newest visible product was added. NOT the
     * products' `updated_at`: every stock movement touches it.
     */
    private function addRentalCategories(SimpleXMLElement $urlset, Organization $tenant): void
    {
        if (! $tenant->supportsRentals()) {
            return;
        }

        RentalCategory::where('organization_id', $tenant->id)
            ->active()
            ->whereHas('services', fn ($services) => $services->where('organization_id', $tenant->id)->active())
            ->withMax(
                ['services as newest_product_at' => fn ($services) => $services->where('services.organization_id', $tenant->id)->active()],
                'created_at'
            )
            ->get()
            ->each(function (RentalCategory $category) use ($urlset) {
                $newest = $category->getAttribute('newest_product_at');

                $this->addUrl(
                    $urlset,
                    route('rental.category', $category->slug),
                    collect([$category->updated_at, $newest === null ? null : Carbon::parse($newest)])->filter()->max()
                );
            });
    }

    private function addPromotions(SimpleXMLElement $urlset, Organization $tenant): void
    {
        Promotion::where('organization_id', $tenant->id)
            ->activeAndValid()
            ->get()
            ->each(
                fn (Promotion $promotion) => $this->addUrl($urlset, route('promotion.show', $promotion->slug), $promotion->updated_at)
            );
    }

    /**
     * @param  Collection<int, int|null>  $categoryIds
     */
    private function addCategoryArchives(SimpleXMLElement $urlset, Organization $tenant, Collection $categoryIds, string $routeName): void
    {
        $categoryIds = $categoryIds->filter()->unique();

        if ($categoryIds->isEmpty()) {
            return;
        }

        Category::where('organization_id', $tenant->id)
            ->whereIn('id', $categoryIds)
            ->get()
            ->each(
                fn (Category $category) => $this->addUrl($urlset, route($routeName, $category->slug), $category->updated_at)
            );
    }

    private function addUrl(SimpleXMLElement $urlset, string $loc, ?Carbon $lastmod): void
    {
        $url = $urlset->addChild('url');
        $url->addChild('loc', htmlspecialchars($loc, ENT_XML1 | ENT_QUOTES, 'UTF-8'));

        if ($lastmod) {
            $url->addChild('lastmod', $lastmod->toAtomString());
        }
    }
}
