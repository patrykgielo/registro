<?php

declare(strict_types=1);

namespace App\Actions\Inventory;

use App\Enums\ServiceUnitStatus;
use App\Exceptions\BranchClosingException;
use App\Models\Location;
use App\Models\Service;
use App\Models\ServiceLocationStock;
use App\Models\ServiceUnit;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One product's equipment leaves a branch that is being closed: to another branch, or out of the
 * company. One product is one transaction and moves wholly; asking again finds nothing to do.
 */
final class MoveBranchEquipment
{
    /**
     * @return bool false when the branch holds nothing of this product
     */
    public function move(User $actor, Location $branch, int $serviceId, int $targetId): bool
    {
        return $this->decide($actor, $branch, $serviceId, $targetId);
    }

    /**
     * Units become "Wycofany", a typed quantity becomes 0. Nothing is deleted.
     *
     * @return bool false when the branch holds nothing of this product
     */
    public function withdraw(User $actor, Location $branch, int $serviceId): bool
    {
        return $this->decide($actor, $branch, $serviceId, null);
    }

    private function decide(User $actor, Location $branch, int $serviceId, ?int $targetId): bool
    {
        CloseBranch::authorize($actor, $branch);

        return DB::transaction(function () use ($branch, $serviceId, $targetId): bool {
            // The product lock is the first statement: checkout, staff rentals and unit moves of
            // this product wait for it, and every plain read below is newer than what they wrote.
            $service = Service::withoutGlobalScope('organization')
                ->where('organization_id', $branch->organization_id)
                ->whereKey($serviceId)
                ->lockForUpdate()
                ->first();

            if ($service === null) {
                throw new BranchClosingException('Nie ma takiego produktu.');
            }

            [$source, $target] = $this->lockBranches($branch, $targetId);

            $stocks = ServiceLocationStock::withoutGlobalScope('organization')
                ->where('service_id', $service->id)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('location_id');

            $units = ServiceUnit::withoutGlobalScope('organization')
                ->where('service_id', $service->id)
                ->where('location_id', $source->id)
                ->where('status', '!=', ServiceUnitStatus::Retired->value)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $typed = (int) ($stocks->get($source->id)?->quantity ?? 0);

            if ($units->isNotEmpty()) {
                $this->moveUnits($units, $target);
            } elseif ($typed > 0) {
                if ($target !== null) {
                    $this->addTyped($service, $target, $stocks->get($target->id), $typed);
                }

                $stocks->get($source->id)->update(['quantity' => 0]);
                $service->recalculateQuantityTotal();
            } else {
                return false;
            }

            return true;
        });
    }

    /**
     * Both branches under a shared lock, so neither is switched on, off or closed until we commit.
     *
     * @return array{0: Location, 1: ?Location}
     */
    private function lockBranches(Location $branch, ?int $targetId): array
    {
        $branches = Location::withoutGlobalScope('organization')
            ->where('organization_id', $branch->organization_id)
            ->whereIn('id', array_filter([$branch->getKey(), $targetId]))
            ->orderBy('id')
            ->sharedLock()
            ->get()
            ->keyBy('id');

        $source = $branches->get($branch->getKey()) ?? throw new BranchClosingException('Nie ma takiego oddziału.');

        CloseBranch::assertReadyForDecisions($source);

        if ($targetId === null) {
            return [$source, null];
        }

        $target = $branches->get($targetId);

        if ($target === null || $target->is($source) || ! $target->is_active || $target->isClosed()) {
            throw new BranchClosingException('Wybierz inny, włączony oddział.');
        }

        return [$source, $target];
    }

    /**
     * Through the model, so each unit keeps a change history and ServiceUnitObserver keeps the stock.
     *
     * @param  Collection<int, ServiceUnit>  $units
     */
    private function moveUnits(Collection $units, ?Location $target): void
    {
        foreach ($units as $unit) {
            $unit->update($target !== null
                ? ['location_id' => $target->id]
                : ['status' => ServiceUnitStatus::Retired]);
        }
    }

    /**
     * A typed quantity arrives on top of what the target has. A target that counts units gets that
     * many unnumbered ones: its quantity is a count of units and would lose a typed number.
     */
    private function addTyped(Service $service, Location $target, ?ServiceLocationStock $row, int $quantity): void
    {
        $atTarget = fn () => ServiceUnit::withoutGlobalScope('organization')
            ->where('service_id', $service->id)
            ->where('location_id', $target->id);

        if ($atTarget()->lockForUpdate()->exists()) {
            ServiceUnit::insertUnnumbered($service->organization_id, $service->id, $target->id, $quantity);
            $total = $atTarget()->where('status', ServiceUnitStatus::Available->value)->count();
        } else {
            $total = (int) ($row?->quantity ?? 0) + $quantity;
        }

        if ($row !== null) {
            $row->update(['quantity' => $total]);

            return;
        }

        ServiceLocationStock::create([
            'organization_id' => $service->organization_id,
            'service_id' => $service->id,
            'location_id' => $target->id,
            'quantity' => $total,
            'is_active' => true,
        ]);
    }
}
