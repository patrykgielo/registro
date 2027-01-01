<?php

declare(strict_types=1);

namespace Tests\Feature\Organizations\Concerns;

use App\Enums\ServiceUnitStatus;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organization;
use App\Models\Rental;
use App\Models\Service;
use App\Models\ServiceLocationStock;
use App\Models\ServiceUnit;
use App\Models\User;
use Spatie\Permission\Models\Role;

/**
 * One company with three branches: the primary one, one more active branch to
 * move equipment into, and the branch being closed (already switched off).
 */
trait BuildsBranches
{
    protected Organization $org;

    protected User $admin;

    protected Location $main;

    protected Location $north;

    protected Location $south;

    protected function buildCompany(): void
    {
        foreach (['super-admin', 'admin', 'staff', 'customer'] as $name) {
            Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
        }

        $this->org = Organization::factory()->equipmentRental()->create();
        session(['tenant_id' => $this->org->id]);

        $this->main = $this->branch('Główna');
        $this->north = $this->branch('Północ');
        $this->south = $this->branch('Południe', ['is_active' => false]);

        $this->admin = $this->member('admin');
        $this->actingAs($this->admin);
    }

    /** @param array<string, mixed> $attributes */
    protected function branch(string $name, array $attributes = [], ?Organization $org = null): Location
    {
        return Location::factory()
            ->for($org ?? $this->org, 'organization')
            ->create(['name' => $name, ...$attributes]);
    }

    protected function member(string $role, ?Organization $org = null): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);
        $user->organizations()->attach(($org ?? $this->org)->id, ['role' => $role]);

        return $user;
    }

    protected function product(string $name, ?Organization $org = null): Service
    {
        return Service::factory()->itemRental()->create([
            'organization_id' => ($org ?? $this->org)->id,
            'name' => $name,
            'quantity_total' => 0,
        ]);
    }

    /** A number somebody typed: a quantity without units behind it. */
    protected function typed(Service $product, Location $branch, int $quantity): void
    {
        ServiceLocationStock::withoutGlobalScope('organization')->updateOrCreate(
            ['service_id' => $product->id, 'location_id' => $branch->id],
            ['organization_id' => $product->organization_id, 'quantity' => $quantity, 'is_active' => true],
        );

        $product->recalculateQuantityTotal();
    }

    protected function unit(
        Service $product,
        Location $branch,
        ?string $number = null,
        ServiceUnitStatus $status = ServiceUnitStatus::Available,
    ): ServiceUnit {
        return ServiceUnit::create([
            'organization_id' => $product->organization_id,
            'service_id' => $product->id,
            'location_id' => $branch->id,
            'identifier' => $number,
            'status' => $status,
        ]);
    }

    protected function stockAt(Service $product, Location $branch): int
    {
        return (int) ServiceLocationStock::withoutGlobalScope('organization')
            ->where('service_id', $product->id)
            ->where('location_id', $branch->id)
            ->value('quantity');
    }

    protected function total(Service $product): int
    {
        return (int) Service::withoutGlobalScope('organization')->whereKey($product->id)->value('quantity_total');
    }

    protected function unitsAt(Service $product, Location $branch, ?ServiceUnitStatus $status = null): int
    {
        return ServiceUnit::withoutGlobalScope('organization')
            ->where('service_id', $product->id)
            ->where('location_id', $branch->id)
            ->when($status, fn ($query) => $query->where('status', $status->value))
            ->count();
    }

    protected function order(string $state, ?Location $pickup, ?Location $itemBranch = null): Order
    {
        $order = Order::factory()->{$state}()->create([
            'organization_id' => $this->org->id,
            'pickup_location_id' => $pickup?->id,
        ]);

        OrderItem::factory()->create([
            'order_id' => $order->id,
            'service_id' => $this->product('Zamówiony '.uniqid())->id,
            'location_id' => $itemBranch?->id,
        ]);

        return $order;
    }

    protected function rental(string $state, Location $branch): Rental
    {
        return Rental::factory()->{$state}()->create([
            'organization_id' => $this->org->id,
            'service_id' => $this->product('Wypożyczony '.uniqid())->id,
            'location_id' => $branch->id,
        ]);
    }

    /** Writes closed_at without the checks, for tests about an already closed branch. */
    protected function markClosed(Location $branch): Location
    {
        $branch->forceFill(['is_active' => false, 'closed_at' => now()])->save();

        return $branch->refresh();
    }
}
