<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Filament\Resources\Locations\LocationResource;
use App\Filament\Resources\Locations\Pages\EditLocation;
use App\Filament\Resources\Locations\Pages\ListLocations;
use App\Models\Location;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The panel has no "Usuń" for a branch: not the primary one, not the only one, not any other. A
 * branch is closed instead (CloseLocation), so history keeps it. Code that deletes a branch is
 * still stopped for the primary and the only one by LocationObserver
 * (tests/Unit/Models/LocationDeletionGuardTest).
 */
class LocationResourceDeleteGuardTest extends TestCase
{
    use RefreshDatabase;

    private Organization $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);

        $this->tenant = Organization::factory()->equipmentRental()->create();
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $admin->organizations()->attach($this->tenant->id, ['role' => 'admin']);

        session(['tenant_id' => $this->tenant->id]);
        $this->actingAs($admin);
    }

    public function test_the_list_has_no_delete_for_one_branch_or_for_many(): void
    {
        Location::factory()->for($this->tenant, 'organization')->create();
        Location::factory()->for($this->tenant, 'organization')->create();

        Livewire::test(ListLocations::class)
            ->assertTableActionDoesNotExist('delete')
            ->assertTableBulkActionDoesNotExist('delete');
    }

    public function test_the_edit_page_has_no_delete(): void
    {
        Location::factory()->for($this->tenant, 'organization')->create();
        $secondary = Location::factory()->for($this->tenant, 'organization')->create();

        Livewire::test(EditLocation::class, ['record' => $secondary->slug])
            ->assertActionDoesNotExist('delete');
    }

    public function test_the_panel_refuses_deletion_of_any_branch(): void
    {
        $primary = Location::factory()->for($this->tenant, 'organization')->create();
        $secondary = Location::factory()->for($this->tenant, 'organization')->create();

        $this->assertFalse(LocationResource::canDelete($primary));
        $this->assertFalse(LocationResource::canDelete($secondary));
        $this->assertFalse(LocationResource::canDeleteAny());
    }
}
