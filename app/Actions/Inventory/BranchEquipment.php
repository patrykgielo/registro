<?php

declare(strict_types=1);

namespace App\Actions\Inventory;

use App\Enums\ServiceUnitStatus;
use App\Models\Location;
use App\Models\Service;
use App\Models\ServiceLocationStock;
use App\Models\ServiceUnit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Products that still have equipment in a branch, so somebody has to decide about them.
 *
 * Where a product has units there, its pieces are the units that are not retired, whatever their
 * status. Where it has none, the pieces are the typed quantity. Retired units need no decision.
 */
final class BranchEquipment
{
    /**
     * @return Collection<int, array{id: int, name: string, pieces: int, units: int, maintenance: int, in_transit: int}>
     */
    public static function of(Location $branch): Collection
    {
        $units = ServiceUnit::withoutGlobalScope('organization')
            ->where('organization_id', $branch->organization_id)
            ->where('location_id', $branch->getKey())
            ->where('status', '!=', ServiceUnitStatus::Retired->value)
            ->toBase()
            ->select('service_id', 'status', DB::raw('count(*) as pieces'))
            ->groupBy('service_id', 'status')
            ->get()
            ->groupBy('service_id');

        $typed = ServiceLocationStock::withoutGlobalScope('organization')
            ->where('organization_id', $branch->organization_id)
            ->where('location_id', $branch->getKey())
            ->where('quantity', '>', 0)
            ->pluck('quantity', 'service_id');

        return Service::withoutGlobalScope('organization')
            ->where('organization_id', $branch->organization_id)
            ->whereIn('id', $units->keys()->merge($typed->keys())->unique()->all())
            ->orderBy('name')
            ->orderBy('id')
            ->toBase()
            ->get(['id', 'name'])
            ->map(function (object $service) use ($units, $typed): array {
                $byStatus = ($units->get($service->id) ?? collect())->pluck('pieces', 'status');

                return [
                    'id' => (int) $service->id,
                    'name' => (string) $service->name,
                    'pieces' => $byStatus->isNotEmpty() ? (int) $byStatus->sum() : (int) $typed->get($service->id),
                    'units' => (int) $byStatus->sum(),
                    'maintenance' => (int) $byStatus->get(ServiceUnitStatus::Maintenance->value, 0),
                    'in_transit' => (int) $byStatus->get(ServiceUnitStatus::InTransit->value, 0),
                ];
            })
            ->values();
    }
}
