<?php

namespace App\Http\Controllers;

use App\Enums\ServiceType;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Services\RentalAvailabilityService;
use App\Support\ContentGrid\ServiceGridCriteria;
use App\Support\ContentGrid\ServiceGridQuery;
use App\Support\LocationContext;
use App\Support\Rental\TileAvailability;
use App\Support\Seo\MetaTagBuilder;
use App\Support\Seo\ServiceBreadcrumbs;
use App\Support\Storefront\CategoryListing;
use App\Support\TenantFeature;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class RentalController extends Controller
{
    public function __construct(
        private readonly RentalAvailabilityService $availability,
        private readonly LocationContext $locations,
    ) {}

    public function index(): View
    {
        $categories = RentalCategory::active()->ordered()
            ->withCount(['services' => fn ($q) => $q->active()])
            ->get();

        $featuredServices = Service::rentable()->active()
            ->with('category')
            ->ordered()
            ->limit(6)
            ->get();

        return view('rentals.index', [
            'categories' => $categories,
            'featuredServices' => $featuredServices,
            'locationAvailability' => $this->locationAvailabilityFor($featuredServices),
        ]);
    }

    /**
     * `/wypozyczalnia/{kategoria}`: search, sorting, "free today" and pagination over the visible
     * products of one category (app/docs/features/oferta-na-stronie/faza-4-kategorie.md, 4A).
     * Visibility and ordering are ServiceGridQuery's; the category and type conditions are spelled
     * out here because its own category step is skipped for a tenant without rentals.
     */
    public function showCategory(Request $request, RentalCategory $category, TileAvailability $tiles): View|RedirectResponse
    {
        $organization = TenantFeature::currentTenant();

        abort_unless(
            $organization !== null && $category->is_active && (int) $category->organization_id === (int) $organization->id,
            404
        );

        $page = CategoryListing::page($request);
        abort_if($page === null, 404);

        $listing = CategoryListing::fromRequest($request);
        $criteria = new ServiceGridCriteria(sort: $listing->sort);

        $inCategory = fn (Builder $query): Builder => $query
            ->where('services.rental_category_id', $category->id)
            ->where('services.service_type', ServiceType::ItemRental->value);

        $categoryTotal = $inCategory(ServiceGridQuery::filtered($criteria, $organization))->count();

        $query = $inCategory(ServiceGridQuery::builder($criteria, $organization));
        $listing->applySearch($query);

        if ($listing->onlyAvailable) {
            // The filter is decided by the number on the tile, so every matching product is counted
            // (one bulk call) before the page can be cut. Only the columns that count needs: the
            // whole category may match, the full rows are loaded for one page below.
            $candidates = $query->select(['services.id', 'services.service_type', 'services.quantity_total'])->get();
            $availability = $tiles->for($candidates);
            $matchingIds = $candidates->pluck('id')->filter(fn (int $id) => ($availability[$id] ?? 0) > 0)->values();
            $total = $matchingIds->count();
        } else {
            $total = $listing->search === null ? $categoryTotal : $query->toBase()->getCountForPagination();
        }

        $url = route('rental.category', $category->slug);

        // Page 1 always exists, also for an empty result.
        if ($page > max(1, (int) ceil($total / CategoryListing::PER_PAGE))) {
            abort_unless($listing->isFiltered(), 404);

            // A filtered list can shrink between two clicks (stock, another branch chosen in the
            // header, which returns to the same address): show it from the start instead of 404.
            return redirect()->to($url.'?'.Arr::query(Arr::except($request->query(), 'page')));
        }

        if ($listing->onlyAvailable) {
            $ids = $matchingIds->forPage($page, CategoryListing::PER_PAGE)->values();
            $rows = $inCategory(ServiceGridQuery::base($organization))->whereIn('services.id', $ids)->get()->keyBy('id');
            $items = $ids->map(fn (int $id) => $rows->get($id))->filter()->values();
            $locationAvailability = array_intersect_key($availability, $ids->flip()->all());
        } else {
            $items = $query->forPage($page, CategoryListing::PER_PAGE)->get();
            $locationAvailability = $tiles->for($items);
        }

        // Every tile links to /wypozyczalnia/{this category}/{product}: hand the already-loaded
        // category to each one instead of letting Service::publicUrl() query it once per tile.
        $items->each(fn (Service $service) => $service->setRelation('category', $category));

        $services = (new LengthAwarePaginator($items, $total, CategoryListing::PER_PAGE, $page, [
            'path' => Paginator::resolveCurrentPath(),
        ]))->appends($listing->query());

        // A sorted or filtered view is the same content as the clean address; page 2 is not.
        $canonicalUrl = $page > 1 && ! $listing->isFiltered() && $listing->hasDefaultSort() ? $url.'?page='.$page : $url;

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
            'schemaCollection' => $listing->isFiltered() || $items->isEmpty()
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

    /**
     * Faza 5.3 (86cbahqgb, plan-wdrozenia.md) — ONE
     * `RentalAvailabilityService::availabilityForServices()` call per listing
     * render, however many services are on the page (constant query count is
     * the entire reason that method exists — see its own docblock and
     * `RentalAvailabilityServiceBulkTest::
     * test_query_count_is_constant_regardless_of_how_many_services_are_passed`),
     * reduced to the single number each tile shows via
     * `availableQuantityFor()` (kontrakt-dostepnosci.md's "missing key in
     * `locations` means ZERO" rule lives there, not re-derived here).
     *
     * "Today" (a single-day window) is a deliberate choice, not the
     * customer's actual rental dates — a catalog tile has no dates yet; it
     * answers "is there anything to rent RIGHT NOW", the live equivalent of
     * the static `quantity_total` badge this replaces.
     *
     * @return array<int, int> serviceId => quantity to display on that tile
     */
    private function locationAvailabilityFor(Collection $services): array
    {
        if ($services->isEmpty()) {
            return [];
        }

        $today = Carbon::today();
        $bulk = $this->availability->availabilityForServices($services, $today, $today);
        $locationId = $this->locations->selectedId();

        return $services->mapWithKeys(fn (Service $service) => [
            $service->id => $this->availability->availableQuantityFor(
                $bulk[$service->id] ?? ['total' => 0, 'locations' => []],
                $locationId
            ),
        ])->all();
    }
}
