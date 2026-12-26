<?php

declare(strict_types=1);

namespace App\Support\Storefront;

use App\Enums\ServiceType;
use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Support\ContentGrid\ServiceGridCriteria;
use App\Support\ContentGrid\ServiceGridQuery;
use App\Support\Rental\TileAvailability;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Arr;

/**
 * One page of rental products: search, sorting, "free today" and pagination, for one category or for the
 * whole catalogue. Visibility and ordering are ServiceGridQuery's; the category and type conditions are
 * spelled out here because its own category step is skipped for a tenant without rentals.
 */
final class RentalListingPage
{
    public function __construct(private readonly TileAvailability $tiles) {}

    /**
     * A page past the end is a 404, or - for a filtered list - a redirect to its start.
     *
     * `total` counts the products before search and "free today".
     *
     * @return RedirectResponse|array{services: LengthAwarePaginator<int, Service>, availability: array<int, int>, total: int}
     */
    public function build(
        Request $request,
        CategoryListing $listing,
        Organization $organization,
        int $page,
        string $url,
        ?RentalCategory $category = null,
    ): RedirectResponse|array {
        $criteria = new ServiceGridCriteria(sort: $listing->sort);

        $inScope = fn (Builder $query): Builder => $query
            ->where('services.service_type', ServiceType::ItemRental->value)
            ->when($category, fn (Builder $q) => $q->where('services.rental_category_id', $category->id));

        $unfiltered = $inScope(ServiceGridQuery::filtered($criteria, $organization))->count();

        $query = $inScope(ServiceGridQuery::builder($criteria, $organization));
        $listing->applySearch($query);

        if ($listing->onlyAvailable) {
            // The filter is decided by the number on the tile, so every matching product is counted
            // (one bulk call) before the page can be cut. Only the columns that count needs: the
            // whole catalogue may match, the full rows are loaded for one page below.
            $candidates = $query->select(['services.id', 'services.service_type', 'services.quantity_total'])->get();
            $availability = $this->tiles->for($candidates);
            $matchingIds = $candidates->pluck('id')->filter(fn (int $id) => ($availability[$id] ?? 0) > 0)->values();
            $total = $matchingIds->count();
        } else {
            $total = $listing->search === null ? $unfiltered : $query->toBase()->getCountForPagination();
        }

        // Page 1 always exists, also for an empty result.
        if ($page > max(1, (int) ceil($total / CategoryListing::PER_PAGE))) {
            abort_unless($listing->isFiltered(), 404);

            // A filtered list can shrink between two clicks (stock, another branch chosen in the
            // header, which returns to the same address): show it from the start instead of 404.
            return redirect()->to($url.'?'.Arr::query(Arr::except($request->query(), 'page')));
        }

        if ($listing->onlyAvailable) {
            $ids = $matchingIds->forPage($page, CategoryListing::PER_PAGE)->values();
            $rows = $inScope(ServiceGridQuery::base($organization))->whereIn('services.id', $ids)->get()->keyBy('id');
            $items = $ids->map(fn (int $id) => $rows->get($id))->filter()->values();
            $availability = array_intersect_key($availability, $ids->flip()->all());
        } else {
            $items = $query->forPage($page, CategoryListing::PER_PAGE)->get();
            $availability = $this->tiles->for($items);
        }

        // Every tile links to /wypozyczalnia/{category}/{product}: never let Service::publicUrl() query
        // the category once per tile.
        if ($category === null) {
            (new EloquentCollection($items->all()))->loadMissing('category');
        } else {
            $items->each(fn (Service $service) => $service->setRelation('category', $category));
        }

        $services = (new LengthAwarePaginator($items, $total, CategoryListing::PER_PAGE, $page, [
            'path' => Paginator::resolveCurrentPath(),
        ]))->appends($listing->query());

        return ['services' => $services, 'availability' => $availability, 'total' => $unfiltered];
    }
}
