<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\Location;
use App\Models\Organization;
use App\Models\Service;
use App\Models\ServiceLocationStock;
use App\Models\ServiceUnit;
use App\Services\RentalAvailabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use RuntimeException;
use Tests\TestCase;

/**
 * Deleting a branch removes its stock rows and units through database cascades, which fire no model
 * events. These tests pin that `services.quantity_total` (the number availability reads when no branch
 * is given) follows, for every caller of Location::delete(), not only the panel.
 */
class LocationDeletionStockTotalTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Location $primary;

    private Location $branch;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->equipmentRental()->create();
        $this->primary = Location::factory()->for($this->org, 'organization')->create();
        $this->branch = Location::factory()->for($this->org, 'organization')->create();
    }

    public function test_total_drops_by_the_quantity_typed_for_the_deleted_branch(): void
    {
        $service = $this->serviceWithStock([$this->primary->id => 3, $this->branch->id => 2]);
        $this->assertSame(5, $service->fresh()->quantity_total);

        $this->branch->delete();

        $this->assertSame(3, $service->fresh()->quantity_total);
    }

    public function test_availability_without_a_branch_no_longer_offers_the_deleted_equipment(): void
    {
        $service = $this->serviceWithStock([$this->primary->id => 3, $this->branch->id => 2]);

        $this->branch->delete();

        $available = app(RentalAvailabilityService::class)->getAvailableQuantity(
            $service->fresh(),
            Carbon::today()->addDays(3),
            Carbon::today()->addDays(5),
        );

        $this->assertSame(3, $available);
    }

    public function test_total_drops_when_the_branch_counts_individual_units(): void
    {
        $service = $this->serviceWithStock([$this->primary->id => 0, $this->branch->id => 0]);
        ServiceUnit::factory()->count(2)->create($this->unitAt($service, $this->primary));
        ServiceUnit::factory()->count(3)->create($this->unitAt($service, $this->branch));
        $this->assertSame(5, $service->fresh()->quantity_total);

        $this->branch->delete();

        $this->assertSame(2, $service->fresh()->quantity_total);
        $this->assertSame(2, ServiceUnit::withoutGlobalScope('organization')->where('service_id', $service->id)->count());
    }

    public function test_a_product_kept_only_in_the_deleted_branch_ends_with_zero(): void
    {
        $service = $this->serviceWithStock([$this->primary->id => 0, $this->branch->id => 4]);

        $this->branch->delete();

        $this->assertSame(0, $service->fresh()->quantity_total);
    }

    /**
     * A product can carry a total that no stock row reflects yet (rows are created with zero for a new
     * branch). Deleting a branch that held none of it takes nothing away, so its number must stay.
     */
    public function test_a_product_with_nothing_in_the_deleted_branch_keeps_its_total(): void
    {
        $service = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'quantity_total' => 7,
        ]);
        $this->setStock($service, $this->primary->id, 0);
        $this->setStock($service, $this->branch->id, 0);

        $this->branch->delete();

        $this->assertSame(7, $service->fresh()->quantity_total);
    }

    public function test_another_companys_products_are_not_touched(): void
    {
        $this->serviceWithStock([$this->primary->id => 1, $this->branch->id => 1]);

        $otherOrg = Organization::factory()->equipmentRental()->create();
        $otherService = Service::factory()->itemRental()->create([
            'organization_id' => $otherOrg->id,
            'quantity_total' => 9,
        ]);

        $this->branch->delete();

        $this->assertSame(9, $otherService->fresh()->quantity_total);
    }

    public function test_a_failure_after_the_delete_leaves_branch_stock_and_total_as_they_were(): void
    {
        $service = $this->serviceWithStock([$this->primary->id => 3, $this->branch->id => 2]);
        Location::deleted(fn () => throw new RuntimeException('simulated failure'));

        try {
            $this->branch->delete();
            $this->fail('Expected the simulated failure to reach the caller.');
        } catch (RuntimeException $e) {
            $this->assertSame('simulated failure', $e->getMessage());
        }

        $this->assertDatabaseHas('locations', ['id' => $this->branch->id]);
        $this->assertDatabaseHas('service_location_stocks', [
            'service_id' => $service->id,
            'location_id' => $this->branch->id,
            'quantity' => 2,
        ]);
        $this->assertSame(5, $service->fresh()->quantity_total);
    }

    /**
     * @param  array<int, int>  $quantities  location id => quantity
     */
    private function serviceWithStock(array $quantities): Service
    {
        $service = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'quantity_total' => 0,
        ]);

        foreach ($quantities as $locationId => $quantity) {
            $this->setStock($service, $locationId, $quantity);
        }

        $service->recalculateQuantityTotal();

        return $service;
    }

    private function setStock(Service $service, int $locationId, int $quantity): void
    {
        ServiceLocationStock::withoutGlobalScope('organization')->updateOrCreate(
            ['service_id' => $service->id, 'location_id' => $locationId],
            ['organization_id' => $service->organization_id, 'quantity' => $quantity],
        );
    }

    /**
     * @return array<string, int>
     */
    private function unitAt(Service $service, Location $location): array
    {
        return [
            'organization_id' => $service->organization_id,
            'service_id' => $service->id,
            'location_id' => $location->id,
        ];
    }
}
