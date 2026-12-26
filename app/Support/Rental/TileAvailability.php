<?php

declare(strict_types=1);

namespace App\Support\Rental;

use App\Enums\ServiceType;
use App\Models\Service;
use App\Services\RentalAvailabilityService;
use App\Support\LocationContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * "How many are free today" for a set of product tiles, computed in bulk.
 *
 * The same numbers as the rental catalogue and the /uslugi listing (their private
 * `locationAvailabilityFor()` methods): one RentalAvailabilityService::availabilityForServices() call
 * for the whole set, then the quantity for the branch the customer picked
 * (LocationContext::selectedId(), or the combined total when none). Used by CMS grids and the rental
 * category page. The catalogue index (RentalController::index) and /uslugi (ServiceController) still
 * carry their own copy - moving them here is a separate, deliberately untouched refactor (it sits on
 * the oversell-critical path).
 *
 * Call it ONCE per grid, never per card: a tile renders once per card, so a query there is an N+1.
 */
final class TileAvailability
{
    public function __construct(
        private readonly RentalAvailabilityService $availability,
        private readonly LocationContext $locations,
    ) {}

    /**
     * Only rentals have a stock dimension; time-slot services are left out (no badge for them).
     *
     * @param  Collection<int, Service>  $services
     * @return array<int, int> serviceId => quantity to show on that tile
     */
    public function for(Collection $services): array
    {
        $rentable = $services
            ->filter(fn ($service) => $service instanceof Service && $service->service_type === ServiceType::ItemRental)
            ->values();

        if ($rentable->isEmpty()) {
            return [];
        }

        $today = Carbon::today();
        $bulk = $this->availability->availabilityForServices($rentable, $today, $today);
        $locationId = $this->locations->selectedId();

        return $rentable->mapWithKeys(fn (Service $service) => [
            $service->id => $this->availability->availableQuantityFor(
                $bulk[$service->id] ?? ['total' => 0, 'locations' => []],
                $locationId
            ),
        ])->all();
    }
}
