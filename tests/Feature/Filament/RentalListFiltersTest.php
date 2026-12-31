<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Enums\RentalStatus;
use App\Filament\Resources\RentalResource\Pages\ListRentals;
use App\Models\Location;
use App\Models\Organization;
use App\Models\Rental;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The panel's rental list: the same branch filter, branch column and choice of several statuses as
 * on the order list (OrderListFiltersTest).
 */
class RentalListFiltersTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Service $service;

    private Location $krakow;

    private Location $gdansk;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['super-admin', 'admin', 'staff'] as $name) {
            Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->org = Organization::factory()->equipmentRental()->create();
        session(['tenant_id' => $this->org->id]);

        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $admin->organizations()->attach($this->org->id, ['role' => 'admin']);
        $this->actingAs($admin);

        $this->service = Service::factory()->itemRental()->create(['organization_id' => $this->org->id]);
        $this->krakow = $this->branch('Oddział Kraków');
        $this->gdansk = $this->branch('Oddział Gdańsk');
    }

    private function branch(string $name, ?Organization $org = null): Location
    {
        return Location::factory()->for($org ?? $this->org, 'organization')->create(['name' => $name]);
    }

    private function rental(?Location $branch, RentalStatus $status = RentalStatus::Confirmed): Rental
    {
        return Rental::factory()->create([
            'organization_id' => $this->org->id,
            'service_id' => $this->service->id,
            'location_id' => $branch?->id,
            'status' => $status,
        ]);
    }

    public function test_several_statuses_can_be_chosen_at_once(): void
    {
        $pending = $this->rental($this->krakow, RentalStatus::Pending);
        $active = $this->rental($this->krakow, RentalStatus::Active);
        $returned = $this->rental($this->krakow, RentalStatus::Returned);

        Livewire::test(ListRentals::class)
            ->filterTable('status', ['pending', 'active'])
            ->assertCanSeeTableRecords([$pending, $active])
            ->assertCanNotSeeTableRecords([$returned]);
    }

    public function test_branch_filter_shows_only_that_branch_also_when_it_is_switched_off(): void
    {
        $here = $this->rental($this->krakow);
        $elsewhere = $this->rental($this->gdansk);
        $nowhere = $this->rental(null);
        $this->krakow->update(['is_active' => false]);

        Livewire::test(ListRentals::class)
            ->filterTable('location_id', $this->krakow->id)
            ->assertCanSeeTableRecords([$here])
            ->assertCanNotSeeTableRecords([$elsewhere, $nowhere])
            ->assertSee('Oddział: Oddział Kraków (wyłączony)');
    }

    public function test_unknown_or_foreign_branch_gives_an_empty_list_that_says_why(): void
    {
        $rental = $this->rental($this->krakow);
        $foreign = $this->branch('Oddział Obcy', Organization::factory()->equipmentRental()->create());

        foreach (['999999', $this->krakow->id.'abc', (string) $foreign->id] as $value) {
            Livewire::withQueryParams(['filters' => ['location_id' => ['value' => $value]]])
                ->test(ListRentals::class)
                ->assertCanNotSeeTableRecords([$rental])
                ->assertSee('Oddział: nieznany lub usunięty')
                ->assertDontSee('Oddział Obcy');
        }
    }

    public function test_column_names_the_branch(): void
    {
        $extra = $this->branch('Oddział Łódź');
        $on = $this->rental($this->krakow);
        $off = $this->rental($this->gdansk);
        $deleted = $this->rental($extra);
        $this->gdansk->update(['is_active' => false]);
        $extra->delete();

        Livewire::test(ListRentals::class)
            ->assertTableColumnStateSet('location_id', 'Oddział Kraków', $on)
            ->assertTableColumnStateSet('location_id', 'Oddział Gdańsk (wyłączony)', $off)
            // A rental keeps no copy of the name, unlike an order.
            ->assertTableColumnStateSet('location_id', null, $deleted->refresh());
    }

    public function test_company_with_one_branch_sees_no_branch_column_or_filter(): void
    {
        $this->gdansk->delete();

        Livewire::test(ListRentals::class)
            ->assertTableColumnHidden('location_id')
            ->assertTableFilterHidden('location_id');
    }
}
