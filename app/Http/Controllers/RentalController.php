<?php

namespace App\Http\Controllers;

use App\Enums\ServiceType;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Support\ContentGrid\ServiceGridCriteria;
use App\Support\ContentGrid\ServiceGridQuery;
use App\Support\Rental\TileAvailability;
use App\Support\Seo\MetaTagBuilder;
use App\Support\Seo\ServiceBreadcrumbs;
use App\Support\Settings\SettingsManager;
use App\Support\Storefront\CategoryListing;
use App\Support\Storefront\CategoryTiles;
use App\Support\Storefront\RentalListingPage;
use App\Support\TenantFeature;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

class RentalController extends Controller
{
    /** Most products without a category shown under the tiles. */
    private const OTHER_PRODUCTS_LIMIT = 24;

    /**
     * `/wypozyczalnia`: category tiles and a search over the whole catalogue. States: searching
     * (results), `?all=1` (every product as a list), tiles (plus products without a category), and - for a
     * tenant with no category to show - the product list itself.
     */
    public function index(
        Request $request,
        RentalListingPage $listingPage,
        TileAvailability $availabilityTiles,
        SettingsManager $settings,
    ): View|RedirectResponse {
        $organization = TenantFeature::currentTenant();
        abort_unless($organization !== null, 404);

        $page = CategoryListing::page($request);
        abort_if($page === null, 404);

        $listing = CategoryListing::fromRequest($request, catalogue: true);
        $layout = $settings->categoryTileLayout();
        // Lists show no tiles (except a search that finds nothing), so they are not built up front.
        $searching = $listing->isFiltered();
        $asList = $searching || $listing->all;
        $tiles = $asList ? collect() : CategoryTiles::forTenant($organization, $layout);
        $url = route('rental.index');

        $services = null;
        $otherProducts = null;

        if ($asList || $tiles->isEmpty()) {
            $result = $listingPage->build($request, $listing, $organization, $page, $url);

            if ($result instanceof RedirectResponse) {
                return $result;
            }

            ['services' => $services, 'availability' => $availability, 'total' => $productTotal] = $result;

            if ($searching && ! $listing->all && $services->total() === 0) {
                $tiles = CategoryTiles::forTenant($organization, $layout);
            }
        } else {
            abort_if($page > 1, 404);

            $rentals = fn (Builder $query): Builder => $query->where('services.service_type', ServiceType::ItemRental->value);
            $productTotal = $rentals(ServiceGridQuery::base($organization))->count();

            $otherProducts = $rentals(ServiceGridQuery::builder(new ServiceGridCriteria, $organization))
                ->whereNull('services.rental_category_id')
                ->limit(self::OTHER_PRODUCTS_LIMIT)
                ->get();
            $otherProducts->each(fn (Service $service) => $service->setRelation('category', null));
            $availability = $availabilityTiles->for($otherProducts);
        }

        $breadcrumbs = ServiceBreadcrumbs::forCatalogue();
        $brand = $settings->brandName();
        $metaTitle = __('rentals.title').' — '.$brand;

        if ($page > 1) {
            $metaTitle .= ' — '.__('rentals.category.page_suffix', ['page' => $page]);
        }

        return view('rentals.index', [
            'listing' => $listing,
            'tiles' => $tiles,
            'tileLayout' => $layout,
            'services' => $services,
            'otherProducts' => $otherProducts,
            'availability' => $availability,
            'productTotal' => $productTotal,
            'categoryTotal' => $asList && $tiles->isEmpty() ? CategoryTiles::count($organization) : $tiles->count(),
            'breadcrumbs' => $breadcrumbs,
            'canonicalUrl' => $listing->canonicalUrl($url, $page),
            'robots' => $listing->isFiltered() || $listing->all || $productTotal === 0 ? 'noindex, follow' : null,
            'schemaBreadcrumbs' => $listing->isFiltered() || $listing->all ? null : $this->jsonLd([
                '@type' => 'BreadcrumbList',
                'itemListElement' => ServiceBreadcrumbs::listItems($breadcrumbs),
            ]),
            'schemaCollection' => null,
            'metaTitle' => $metaTitle,
            'metaDescription' => __('rentals.index.meta_description', ['name' => $brand]),
        ]);
    }

    /**
     * `/wypozyczalnia/{kategoria}`: search, sorting, "free today" and pagination over the visible
     * products of one category (app/docs/features/oferta-na-stronie/faza-4-kategorie.md, 4A).
     */
    public function showCategory(Request $request, RentalCategory $category, RentalListingPage $listingPage): View|RedirectResponse
    {
        $organization = TenantFeature::currentTenant();

        abort_unless(
            $organization !== null && $category->is_active && (int) $category->organization_id === (int) $organization->id,
            404
        );

        $page = CategoryListing::page($request);
        abort_if($page === null, 404);

        $listing = CategoryListing::fromRequest($request);
        $url = route('rental.category', $category->slug);
        $result = $listingPage->build($request, $listing, $organization, $page, $url, $category);

        if ($result instanceof RedirectResponse) {
            return $result;
        }

        ['services' => $services, 'availability' => $locationAvailability, 'total' => $categoryTotal] = $result;

        $canonicalUrl = $listing->canonicalUrl($url, $page);
        $breadcrumbs = ServiceBreadcrumbs::forCategory($category);
        $meta = MetaTagBuilder::forModel($category);

        if ($page > 1) {
            $meta['metaTitle'] .= ' — '.__('rentals.category.page_suffix', ['page' => $page]);
        }

        return view('rentals.category', [
            'category' => $category,
            'services' => $services,
            'locationAvailability' => $locationAvailability,
            // The sidebar and pills need no more than this (`body` can be large).
            'allCategories' => RentalCategory::where('organization_id', $organization->id)->active()->ordered()
                ->get(['id', 'name', 'slug', 'icon']),
            'listing' => $listing,
            'showToolbar' => $categoryTotal >= CategoryListing::TOOLBAR_THRESHOLD || $listing->isFiltered(),
            'categoryTotal' => $categoryTotal,
            // Repeated on page 2 or a filtered view it would be duplicate content.
            'bodyHtml' => $page === 1 && ! $listing->isFiltered() && $listing->hasDefaultSort()
                ? $this->readableHtml($category->body)
                : null,
            'breadcrumbs' => $breadcrumbs,
            'canonicalUrl' => $canonicalUrl,
            'robots' => $listing->isFiltered() || $categoryTotal === 0 ? 'noindex, follow' : null,
            'schemaBreadcrumbs' => $listing->isFiltered() ? null : $this->jsonLd([
                '@type' => 'BreadcrumbList',
                'itemListElement' => ServiceBreadcrumbs::listItems($breadcrumbs),
            ]),
            'schemaCollection' => $listing->isFiltered() || $services->isEmpty()
                ? null
                : $this->collectionSchema($category, $services, $canonicalUrl, $meta['metaDescription']),
            ...$meta,
        ]);
    }

    /** The editor's HTML, sanitised, or null when nothing to read or see is left of it. */
    private function readableHtml(?string $html): ?string
    {
        if (blank($html)) {
            return null;
        }

        $clean = (string) clean($html);
        $text = html_entity_decode(strip_tags($clean, '<img>'), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return preg_replace('/[\s\p{Z}]+/u', '', $text) === '' ? null : $clean;
    }

    /**
     * CollectionPage with the products of the current page; positions continue across pages.
     *
     * @param  LengthAwarePaginator<int, Service>  $services
     */
    private function collectionSchema(RentalCategory $category, LengthAwarePaginator $services, string $url, ?string $description): string
    {
        $offset = ($services->currentPage() - 1) * $services->perPage();

        return $this->jsonLd(array_filter([
            '@type' => 'CollectionPage',
            'name' => $category->name,
            'description' => $description,
            'url' => $url,
            'mainEntity' => [
                '@type' => 'ItemList',
                'itemListElement' => collect($services->items())->values()->map(fn (Service $service, int $index) => [
                    '@type' => 'ListItem',
                    'position' => $offset + $index + 1,
                    'url' => $service->publicUrl(),
                ])->all(),
            ],
        ]));
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function jsonLd(array $node): string
    {
        return json_encode(
            ['@context' => 'https://schema.org', ...$node],
            JSON_PRETTY_PRINT | JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
    }
}
