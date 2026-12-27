<?php

declare(strict_types=1);

namespace Tests\Feature\Cms\Concerns;

use App\Enums\ServiceType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organization;
use App\Models\Service;
use Illuminate\Support\Facades\DB;

/**
 * Small catalogue builders shared by the automatic "Siatka treści" tests. Every product is created
 * for an explicit organisation - these tests deliberately run with NO resolved tenant, so what they
 * prove about isolation comes from the query's own organization_id, not from the global scope.
 */
trait BuildsGridCatalogue
{
    private static int $gridProductNumber = 0;

    protected function gridOrg(string $bookingType = 'both'): Organization
    {
        return Organization::factory()->create(['booking_type' => $bookingType]);
    }

    /**
     * A visible rental (item_rental): active, no publication needed.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function rental(Organization $org, array $attributes = []): Service
    {
        $n = ++self::$gridProductNumber;

        return Service::factory()->itemRental()->create(array_merge([
            'organization_id' => $org->id,
            'rental_category_id' => null,
            'name' => 'Wiertarka '.$n,
            'slug' => 'wiertarka-'.$n,
            'quantity_total' => 5,
            'price_per_day' => 100,
            'price' => 100,
            'price_on_request' => false,
            'sort_order' => 50,
        ], $attributes));
    }

    /**
     * A visible time_slot service: active AND published in the past.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function slot(Organization $org, array $attributes = []): Service
    {
        $n = ++self::$gridProductNumber;

        return Service::factory()->create(array_merge([
            'organization_id' => $org->id,
            'service_type' => ServiceType::TimeSlot,
            'name' => 'Usługa '.$n,
            'slug' => 'usluga-'.$n,
            'price' => 200,
            'price_from' => null,
            'published_at' => now()->subDays(60),
            'is_active' => true,
            'sort_order' => 50,
        ], $attributes));
    }

    /**
     * A real (paid) order containing the product, created now.
     */
    protected function orderFor(Organization $org, Service $service, string $status = 'paid'): Order
    {
        $order = Order::factory()->create(['organization_id' => $org->id, 'status' => $status]);
        OrderItem::factory()->create(['order_id' => $order->id, 'service_id' => $service->id, 'quantity' => 1]);

        return $order;
    }

    /**
     * Move a product's timestamps without going through the model (no hooks, no touched updated_at).
     */
    protected function backdate(Service $service, ?int $createdDaysAgo = null, ?int $publishedDaysAgo = null): Service
    {
        $update = [];
        if ($createdDaysAgo !== null) {
            $update['created_at'] = now()->subDays($createdDaysAgo);
        }
        if ($publishedDaysAgo !== null) {
            $update['published_at'] = now()->subDays($publishedDaysAgo);
        }

        DB::table('services')->where('id', $service->id)->update($update);

        return $service->refresh();
    }
}
