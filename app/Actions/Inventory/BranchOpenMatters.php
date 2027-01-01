<?php

declare(strict_types=1);

namespace App\Actions\Inventory;

use App\Models\Location;
use App\Models\Order;
use App\Models\Rental;
use App\Services\TenantObligationService;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a branch still has to finish before its equipment may be moved.
 *
 * An order counts when it is picked up there OR one of its items stands there. Orders with no
 * branch at all are counted apart for the whole company; they block nothing.
 *
 * The company is filtered by hand, so the answer does not depend on who asks.
 */
final readonly class BranchOpenMatters
{
    public function __construct(
        public int $orders,
        public int $rentals,
        public int $ordersWithoutBranch,
    ) {}

    public static function of(Location $branch): self
    {
        $inFlight = fn (): Builder => Order::withoutGlobalScope('organization')
            ->where('organization_id', $branch->organization_id)
            ->whereIn('status', TenantObligationService::IN_FLIGHT_ORDER_STATUSES);

        $itemsWhere = fn (Closure $where): Closure => fn (Builder $items) => $where($items->withoutGlobalScope('organization'));

        return new self(
            orders: $inFlight()->atBranch((int) $branch->getKey())->count(),
            rentals: Rental::withoutGlobalScope('organization')
                ->where('organization_id', $branch->organization_id)
                ->where('location_id', $branch->getKey())
                ->whereIn('status', TenantObligationService::openRentalStatuses())
                ->count(),
            ordersWithoutBranch: $inFlight()
                ->whereNull('pickup_location_id')
                ->whereDoesntHave('items', $itemsWhere(fn (Builder $items) => $items->whereNotNull('location_id')))
                ->count(),
        );
    }

    public function any(): bool
    {
        return $this->orders > 0 || $this->rentals > 0;
    }

    public function describe(): string
    {
        return "Niezakończone zamówienia: {$this->orders}, wypożyczenia: {$this->rentals}";
    }
}
