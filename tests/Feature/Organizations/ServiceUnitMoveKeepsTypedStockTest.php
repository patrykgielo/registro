<?php

declare(strict_types=1);

namespace Tests\Feature\Organizations;

use App\Enums\ServiceUnitStatus;
use App\Filament\Resources\ServiceResource\Pages\EditService;
use App\Filament\Resources\ServiceResource\RelationManagers\UnitsRelationManager;
use App\Models\Location;
use App\Models\Organization;
use App\Models\Service;
use App\Models\ServiceLocationStock;
use App\Models\ServiceUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * ClickUp 123k99d4uyw: a branch may carry a quantity somebody typed, with no
 * units behind it. Moving a unit into such a branch used to overwrite that
 * number with the count of units (5 typed + 2 moved showed 2).
 *
 * A moved unit comes ON TOP of the typed quantity. That differs from ADDING
 * the first unit, which is one of the typed ones
 * (UnitCreationPreservesManualStockQuantityTest).
 */
class ServiceUnitMoveKeepsTypedStockTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Location $source;

    private Location $target;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->equipmentRental()->create();
        $this->source = Location::factory()->for($this->org, 'organization')->create();
        $this->target = Location::factory()->for($this->org, 'organization')->create();
        $this->service = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'quantity_total' => 0,
        ]);
    }

    public function test_moved_units_are_added_to_the_quantity_typed_in_the_target_branch(): void
    {
        $first = $this->unitAt($this->source, 'KOP-01');
        $second = $this->unitAt($this->source, 'KOP-02');
        $this->typeQuantity($this->target, 5);

        $first->update(['location_id' => $this->target->id]);
        $this->assertStock(source: 1, target: 6);

        $second->update(['location_id' => $this->target->id]);
        $this->assertStock(source: 0, target: 7);

        $units = $this->unitsAt($this->target);
        $this->assertCount(7, $units);
        $this->assertEqualsCanonicalizing(['KOP-01', 'KOP-02'], $units->pluck('identifier')->filter()->values()->all());
        $this->assertCount(5, $units->whereNull('identifier')->where('status', ServiceUnitStatus::Available));
    }

    public function test_moving_units_in_maintenance_does_not_zero_the_target_branch(): void
    {
        $first = $this->unitAt($this->source, 'KOP-01', ServiceUnitStatus::Maintenance);
        $second = $this->unitAt($this->source, 'KOP-02', ServiceUnitStatus::Maintenance);
        $this->typeQuantity($this->target, 5);

        $first->update(['location_id' => $this->target->id]);
        $second->update(['location_id' => $this->target->id]);

        $this->assertStock(source: 0, target: 5);

        $first->update(['status' => ServiceUnitStatus::Available]);

        $this->assertStock(source: 0, target: 6);
    }

    public function test_moving_a_unit_and_sending_it_to_maintenance_in_one_save_keeps_the_typed_quantity(): void
    {
        $unit = $this->unitAt($this->source, 'KOP-01');
        $this->typeQuantity($this->target, 5);

        $unit->update(['location_id' => $this->target->id, 'status' => ServiceUnitStatus::Maintenance]);

        $this->assertStock(source: 0, target: 5);
    }

    public function test_moving_a_unit_there_and_back_does_not_multiply_stock(): void
    {
        $unit = $this->unitAt($this->source, 'KOP-01');
        $this->typeQuantity($this->target, 5);

        foreach (range(1, 3) as $ignored) {
            $unit->update(['location_id' => $this->target->id]);
            $this->assertStock(source: 0, target: 6);

            $unit->update(['location_id' => $this->source->id]);
            $this->assertStock(source: 1, target: 5);
        }

        $this->assertCount(5, $this->unitsAt($this->target));
    }

    public function test_a_target_branch_that_already_has_units_gets_no_extra_ones(): void
    {
        $this->unitAt($this->target, 'GDA-01');
        $unit = $this->unitAt($this->source, 'KOP-01');

        $unit->update(['location_id' => $this->target->id]);

        $this->assertStock(source: 0, target: 2);
        $this->assertCount(2, $this->unitsAt($this->target));
    }

    public function test_an_empty_target_branch_gets_no_extra_units(): void
    {
        $unit = $this->unitAt($this->source, 'KOP-01');
        ServiceLocationStock::withoutGlobalScope('organization')
            ->where('service_id', $this->service->id)
            ->where('location_id', $this->target->id)
            ->delete();

        $unit->update(['location_id' => $this->target->id]);

        $this->assertStock(source: 0, target: 1);
        $this->assertCount(1, $this->unitsAt($this->target));
    }

    /**
     * The quantity field has no upper limit, and one INSERT may bind at most
     * 65535 values on MySQL: 6553 units. Only the MySQL run can fail here.
     */
    public function test_a_large_typed_quantity_is_kept(): void
    {
        $unit = $this->unitAt($this->source, 'KRZ-01');
        $this->typeQuantity($this->target, 7000);

        $unit->update(['location_id' => $this->target->id]);

        $this->assertStock(source: 0, target: 7001);
    }

    public function test_another_companys_stock_is_left_alone(): void
    {
        $otherOrg = Organization::factory()->equipmentRental()->create();
        $otherLocation = Location::factory()->for($otherOrg, 'organization')->create();
        $otherService = Service::factory()->itemRental()->create([
            'organization_id' => $otherOrg->id,
            'quantity_total' => 9,
        ]);
        ServiceLocationStock::withoutGlobalScope('organization')->updateOrCreate(
            ['service_id' => $otherService->id, 'location_id' => $otherLocation->id],
            ['organization_id' => $otherOrg->id, 'quantity' => 9],
        );

        $unit = $this->unitAt($this->source, 'KOP-01');
        $this->typeQuantity($this->target, 5);
        $unit->update(['location_id' => $this->target->id]);

        $this->assertStock(source: 0, target: 6);
        $this->assertSame(9, $otherService->fresh()->quantity_total);
        $this->assertSame(0, ServiceUnit::withoutGlobalScope('organization')->where('organization_id', $otherOrg->id)->count());
        $this->assertSame(
            0,
            ServiceUnit::withoutGlobalScope('organization')->where('organization_id', '!=', $this->org->id)->count(),
        );
    }

    public function test_a_move_whose_recalculation_fails_changes_nothing(): void
    {
        $unit = $this->unitAt($this->source, 'KOP-01');
        $this->typeQuantity($this->target, 5);
        ServiceUnit::updated(fn () => throw new \RuntimeException('failure after the write'));

        try {
            $unit->update(['location_id' => $this->target->id]);
            $this->fail('the move must not succeed');
        } catch (\RuntimeException $e) {
            $this->assertSame('failure after the write', $e->getMessage());
        }

        $this->assertSame($this->source->id, $unit->fresh()->location_id);
        $this->assertStock(source: 1, target: 5);
        $this->assertCount(0, $this->unitsAt($this->target));
    }

    public function test_a_deletion_whose_recalculation_fails_changes_nothing(): void
    {
        $unit = $this->unitAt($this->source, 'KOP-01');
        ServiceUnit::deleted(fn () => throw new \RuntimeException('failure after the write'));

        try {
            $unit->delete();
            $this->fail('the deletion must not succeed');
        } catch (\RuntimeException $e) {
            $this->assertSame('failure after the write', $e->getMessage());
        }

        $this->assertCount(1, $this->unitsAt($this->source));
        $this->assertStock(source: 1, target: 0);
    }

    /**
     * ClickUp 123k99d4wzj: a list loaded before the move still names the old branch. The unit
     * leaves the branch it stands in now, and the quantity typed in the old one meanwhile stays.
     */
    public function test_deleting_a_unit_that_was_moved_after_it_was_loaded_recalculates_its_present_branch(): void
    {
        $unit = $this->unitAt($this->source, 'KOP-01');
        $this->typeQuantity($this->target, 5);
        $loadedEarlier = ServiceUnit::withoutGlobalScope('organization')->findOrFail($unit->id);

        $unit->update(['location_id' => $this->target->id]);
        $this->typeQuantity($this->source, 3);
        $this->assertStock(source: 3, target: 6);

        $loadedEarlier->delete();

        $this->assertStock(source: 3, target: 5);
        $this->assertCount(5, $this->unitsAt($this->target));
    }

    /** Two people delete the same unit; a quantity typed between the two must survive the second. */
    public function test_deleting_a_unit_that_is_already_gone_changes_nothing(): void
    {
        $unit = $this->unitAt($this->source, 'KOP-01');
        $loadedEarlier = ServiceUnit::withoutGlobalScope('organization')->findOrFail($unit->id);

        $this->assertTrue($unit->delete());
        $this->typeQuantity($this->source, 3);

        $this->assertFalse($loadedEarlier->delete());

        $this->assertStock(source: 3, target: 0);
    }

    public function test_deleting_a_unit_ignores_a_branch_that_was_never_saved(): void
    {
        $unit = $this->unitAt($this->source, 'KOP-01');
        $this->typeQuantity($this->target, 5);

        $unit->location_id = $this->target->id;
        $unit->delete();

        $this->assertStock(source: 0, target: 5);
    }

    public function test_changing_the_branch_in_the_panel_keeps_the_typed_quantity(): void
    {
        $this->actingAsAdmin();

        $unit = $this->unitAt($this->source, 'KOP-01');
        $this->typeQuantity($this->target, 5);

        Livewire::test(UnitsRelationManager::class, [
            'ownerRecord' => $this->service,
            'pageClass' => EditService::class,
        ])
            ->callTableAction('edit', $unit, data: ['location_id' => $this->target->id])
            ->assertHasNoTableActionErrors();

        $this->assertSame($this->target->id, $unit->fresh()->location_id);
        $this->assertStock(source: 0, target: 6);
    }

    public function test_a_unit_cannot_be_moved_to_another_companys_branch_in_the_panel(): void
    {
        $foreign = Location::factory()->for(Organization::factory()->equipmentRental()->create(), 'organization')->create();
        $this->actingAsAdmin();
        $unit = $this->unitAt($this->source, 'KOP-01');

        Livewire::test(UnitsRelationManager::class, [
            'ownerRecord' => $this->service,
            'pageClass' => EditService::class,
        ])
            ->callTableAction('edit', $unit, data: ['location_id' => $foreign->id])
            ->assertHasTableActionErrors(['location_id']);

        $this->assertSame($this->source->id, $unit->fresh()->location_id);
    }

    private function actingAsAdmin(): void
    {
        foreach (['super-admin', 'admin', 'staff'] as $name) {
            Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }
        session(['tenant_id' => $this->org->id]);
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $admin->organizations()->attach($this->org->id, ['role' => 'admin']);
        $this->actingAs($admin);
    }

    private function unitAt(
        Location $location,
        string $identifier,
        ServiceUnitStatus $status = ServiceUnitStatus::Available,
    ): ServiceUnit {
        return ServiceUnit::withoutGlobalScope('organization')->create([
            'organization_id' => $this->org->id,
            'service_id' => $this->service->id,
            'location_id' => $location->id,
            'identifier' => $identifier,
            'status' => $status,
        ]);
    }

    /** What the inline edit in "Stany magazynowe" does. */
    private function typeQuantity(Location $location, int $quantity): void
    {
        ServiceLocationStock::withoutGlobalScope('organization')->updateOrCreate(
            ['service_id' => $this->service->id, 'location_id' => $location->id],
            ['organization_id' => $this->org->id, 'quantity' => $quantity],
        );
        $this->service->recalculateQuantityTotal();
    }

    private function unitsAt(Location $location): \Illuminate\Support\Collection
    {
        return ServiceUnit::withoutGlobalScope('organization')
            ->where('service_id', $this->service->id)
            ->where('location_id', $location->id)
            ->get();
    }

    private function assertStock(int $source, int $target): void
    {
        $quantity = fn (Location $location): int => (int) ServiceLocationStock::withoutGlobalScope('organization')
            ->where('service_id', $this->service->id)
            ->where('location_id', $location->id)
            ->value('quantity');

        $this->assertSame($target, $quantity($this->target), 'target branch');
        $this->assertSame($source, $quantity($this->source), 'source branch');
        $this->assertSame($source + $target, $this->service->fresh()->quantity_total, 'total of the product');
    }
}
