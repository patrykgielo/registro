<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organization;
use App\Models\Service;
use App\Models\User;
use App\Models\VehicleType;
use App\Support\ContentGrid\ServiceGridCriteria;
use App\Support\ContentGrid\ServiceGridQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Cms\Concerns\BuildsGridCatalogue;
use Tests\TestCase;

/**
 * "Najczęściej zamawiane" (offer phase 1, step 1.4): popularity = number of DISTINCT real orders in
 * the last 90 days (plus confirmed bookings for time-slot services), never pieces, never another
 * tenant's data. Runs on SQLite here and MySQL 8 in the gate (ONLY_FULL_GROUP_BY, the LEFT JOINs).
 */
class ServiceGridPopularitySortTest extends TestCase
{
    use BuildsGridCatalogue;
    use RefreshDatabase;

    private Organization $org;

    private VehicleType $vehicleType;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();
        $this->org = $this->gridOrg();
        $this->vehicleType = VehicleType::factory()->create();
    }

    /**
     * @return array<int, string>
     */
    private function popular(?Organization $org = null): array
    {
        return ServiceGridQuery::resolve(
            ServiceGridCriteria::fromBlockData(['sort' => 'popular', 'limit' => 24]),
            $org ?? $this->org
        )->pluck('name')->all();
    }

    /**
     * One order containing the given products.
     *
     * @param  array<int, Service>  $services
     */
    private function order(Organization $org, array $services, string $status = 'paid', int $daysAgo = 1, int $quantity = 1): Order
    {
        $order = Order::factory()->create(['organization_id' => $org->id, 'status' => $status]);

        foreach ($services as $service) {
            OrderItem::factory()->create([
                'order_id' => $order->id,
                'service_id' => $service->id,
                'quantity' => $quantity,
            ]);
        }

        DB::table('orders')->where('id', $order->id)->update(['created_at' => now()->subDays($daysAgo)]);

        return $order;
    }

    private function booking(Organization $org, Service $service, AppointmentStatus $status = AppointmentStatus::Confirmed, int $daysAgo = 1): Appointment
    {
        // Each booking gets its own staff member: the observer demands the 'staff' role, and a shared
        // one would collide with the double-booking guard on equal date and time.
        $staff = User::factory()->create();
        $staff->assignRole('staff');

        $appointment = Appointment::factory()->create([
            'staff_id' => $staff->id,
            'vehicle_type_id' => $this->vehicleType->id,
            'organization_id' => $org->id,
            'service_id' => $service->id,
            'status' => $status,
        ]);

        DB::table('appointments')->where('id', $appointment->id)->update(['created_at' => now()->subDays($daysAgo)]);

        return $appointment;
    }

    public function test_more_orders_means_earlier(): void
    {
        $once = $this->rental($this->org, ['name' => 'Raz', 'sort_order' => 1]);
        $thrice = $this->rental($this->org, ['name' => 'Trzy razy', 'sort_order' => 2]);
        $never = $this->rental($this->org, ['name' => 'Wcale', 'sort_order' => 0]);

        $this->order($this->org, [$once]);
        foreach (range(1, 3) as $i) {
            $this->order($this->org, [$thrice]);
        }

        $this->assertSame(['Trzy razy', 'Raz', 'Wcale'], $this->popular());
    }

    public function test_only_real_orders_count(): void
    {
        $paid = $this->rental($this->org, ['name' => 'Opłacone', 'sort_order' => 9]);
        $unpaid = $this->rental($this->org, ['name' => 'Nieopłacone', 'sort_order' => 1]);
        $cancelled = $this->rental($this->org, ['name' => 'Anulowane', 'sort_order' => 2]);
        $refunded = $this->rental($this->org, ['name' => 'Zwrócone', 'sort_order' => 3]);

        $this->order($this->org, [$paid], 'paid');
        $this->order($this->org, [$unpaid], 'pending_payment');
        $this->order($this->org, [$cancelled], 'cancelled');
        $this->order($this->org, [$refunded], 'refunded');

        // Only "Opłacone" has demand; the rest fall back to the manual order.
        $this->assertSame(['Opłacone', 'Nieopłacone', 'Anulowane', 'Zwrócone'], $this->popular());
    }

    public function test_every_real_status_counts(): void
    {
        $products = [];
        foreach (['paid', 'confirmed', 'in_progress', 'completed'] as $i => $status) {
            $products[$status] = $this->rental($this->org, ['name' => $status, 'sort_order' => 10 - $i]);
            $this->order($this->org, [$products[$status]], $status);
        }
        $none = $this->rental($this->org, ['name' => 'brak', 'sort_order' => 0]);

        $this->assertSame('brak', $this->popular()[4]);
    }

    public function test_the_window_is_ninety_days(): void
    {
        $recent = $this->rental($this->org, ['name' => 'Ostatnio', 'sort_order' => 2]);
        $old = $this->rental($this->org, ['name' => 'Dawno', 'sort_order' => 1]);

        $this->order($this->org, [$recent], daysAgo: 89);
        $this->order($this->org, [$old], daysAgo: 91);

        $this->assertSame(['Ostatnio', 'Dawno'], $this->popular());
    }

    public function test_pieces_do_not_count_only_distinct_orders(): void
    {
        $bulk = $this->rental($this->org, ['name' => 'Dziesięć sztuk', 'sort_order' => 2]);
        $two = $this->rental($this->org, ['name' => 'Dwa zamówienia', 'sort_order' => 1]);

        $this->order($this->org, [$bulk], quantity: 10);
        $this->order($this->org, [$two]);
        $this->order($this->org, [$two]);

        $this->assertSame(['Dwa zamówienia', 'Dziesięć sztuk'], $this->popular());
    }

    public function test_one_order_with_several_lines_of_the_same_product_counts_once(): void
    {
        $lines = $this->rental($this->org, ['name' => 'Trzy pozycje', 'sort_order' => 1]);
        $orders = $this->rental($this->org, ['name' => 'Dwa zamówienia', 'sort_order' => 2]);

        $order = $this->order($this->org, [$lines]);
        foreach (range(1, 2) as $i) {
            OrderItem::factory()->create(['order_id' => $order->id, 'service_id' => $lines->id, 'quantity' => 1]);
        }
        $this->order($this->org, [$orders]);
        $this->order($this->org, [$orders]);

        // 3 lines in ONE order = 1; two separate orders = 2.
        $this->assertSame(['Dwa zamówienia', 'Trzy pozycje'], $this->popular());
    }

    public function test_another_tenants_orders_never_influence_the_order(): void
    {
        $other = $this->gridOrg();
        $a = $this->rental($this->org, ['name' => 'A', 'sort_order' => 1]);
        $b = $this->rental($this->org, ['name' => 'B', 'sort_order' => 2]);

        // The foreign tenant's orders reference MY product ids - a raw-subquery tenant leak would
        // reorder my list.
        foreach (range(1, 5) as $i) {
            $order = Order::factory()->create(['organization_id' => $other->id, 'status' => 'paid']);
            DB::table('order_items')->insert([
                'order_id' => $order->id,
                'service_id' => $b->id,
                'service_name' => 'x',
                'quantity' => 1,
                'start_date' => now()->toDateString(),
                'end_date' => now()->toDateString(),
                'rental_days' => 1,
                'unit_price' => 1,
                'total_price' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->assertSame(['A', 'B'], $this->popular());
    }

    public function test_no_orders_at_all_means_the_manual_order_and_it_is_stable(): void
    {
        $this->rental($this->org, ['name' => 'C', 'sort_order' => 3]);
        $this->rental($this->org, ['name' => 'A', 'sort_order' => 1]);
        $this->rental($this->org, ['name' => 'B', 'sort_order' => 1]);

        $first = $this->popular();

        $this->assertSame(['A', 'B', 'C'], $first, 'equal sort_order breaks by id');
        $this->assertSame($first, $this->popular());
    }

    public function test_equal_demand_falls_back_to_manual_order_then_id(): void
    {
        $x = $this->rental($this->org, ['name' => 'X', 'sort_order' => 5]);
        $y = $this->rental($this->org, ['name' => 'Y', 'sort_order' => 1]);
        $this->order($this->org, [$x]);
        $this->order($this->org, [$y]);

        $this->assertSame(['Y', 'X'], $this->popular());
    }

    public function test_confirmed_bookings_lift_a_time_slot_service(): void
    {
        $booked = $this->slot($this->org, ['name' => 'Rezerwowana', 'sort_order' => 2]);
        $idle = $this->slot($this->org, ['name' => 'Bez rezerwacji', 'sort_order' => 1]);
        $pending = $this->slot($this->org, ['name' => 'Oczekująca', 'sort_order' => 0]);

        $this->booking($this->org, $booked, AppointmentStatus::Confirmed);
        $this->booking($this->org, $booked, AppointmentStatus::Completed);
        $this->booking($this->org, $pending, AppointmentStatus::Pending);
        $this->booking($this->org, $pending, AppointmentStatus::Cancelled);

        $this->assertSame(['Rezerwowana', 'Oczekująca', 'Bez rezerwacji'], $this->popular());
    }

    public function test_old_bookings_and_other_tenants_bookings_do_not_count(): void
    {
        $other = $this->gridOrg();
        $first = $this->slot($this->org, ['name' => 'Pierwsza', 'sort_order' => 1]);
        $second = $this->slot($this->org, ['name' => 'Druga', 'sort_order' => 2]);

        $this->booking($this->org, $second, AppointmentStatus::Confirmed, daysAgo: 120);
        // Foreign-tenant booking pointing at MY service id
        $this->booking($other, $second, AppointmentStatus::Confirmed);

        $this->assertSame(['Pierwsza', 'Druga'], $this->popular());
    }

    public function test_orders_and_bookings_add_up(): void
    {
        $mixed = $this->rental($this->org, ['name' => 'Zamówienia', 'sort_order' => 3]);
        $booked = $this->slot($this->org, ['name' => 'Rezerwacje', 'sort_order' => 2]);
        $nothing = $this->rental($this->org, ['name' => 'Nic', 'sort_order' => 1]);

        $this->order($this->org, [$mixed]);
        $this->order($this->org, [$mixed]);
        $this->booking($this->org, $booked);

        $this->assertSame(['Zamówienia', 'Rezerwacje', 'Nic'], $this->popular());
    }
}
