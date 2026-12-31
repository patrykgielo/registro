<?php

declare(strict_types=1);

namespace Tests\Feature\Cart;

use App\Http\Middleware\ResolveTenant;
use App\Jobs\IngestAnalyticsEventsJob;
use App\Jobs\MarkCartsAbandonedJob;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Service;
use App\Models\User;
use App\Services\Cart\CartService;
use App\Services\RentalAvailabilityService;
use App\Support\LocationContext;
use App\Support\Settings\SettingsManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The cart waits for the customer. A break of 30 minutes since its last USE is only counted for the statistics
 * (MarkCartsAbandonedJob reads `carts.updated_at`; changing a line never writes the cart row by itself).
 */
class CartActivityTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $user;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([ThrottleRequests::class]);
        Queue::fake([IngestAnalyticsEventsJob::class]);

        $this->travelTo(Carbon::parse('2026-06-01 10:00:00'));

        $this->org = Organization::factory()->equipmentRental()->create();
        $this->user = User::factory()->create();
        $this->service = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'quantity_total' => 50,
            'price_per_day' => 100,
        ]);
    }

    private function actingAsTenantCustomer(): static
    {
        $org = $this->org;

        $this->app->bind(ResolveTenant::class, fn () => new class($org)
        {
            public function __construct(private Organization $org) {}

            public function handle($request, $next)
            {
                $request->attributes->set('tenant', $this->org);

                return $next($request);
            }
        });

        return $this->actingAs($this->user);
    }

    private function cartWithTwoLines(): Cart
    {
        $cart = Cart::factory()->active()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
        ]);

        CartItem::factory()->count(2)->create([
            'cart_id' => $cart->id,
            'service_id' => $this->service->id,
            'quantity' => 1,
            'start_date' => '2026-06-10',
            'end_date' => '2026-06-12',
            'rental_days' => 3,
            'unit_price' => 100.00,
            'total_price' => 300.00,
        ]);

        return $cart;
    }

    private function runAbandonmentJob(): void
    {
        $this->app->call([new MarkCartsAbandonedJob, 'handle']);
    }

    private function addToCart(): void
    {
        $this->actingAsTenantCustomer()
            ->post(route('cart.add'), [
                'service_id' => $this->service->id,
                'start_date' => '2026-06-20',
                'end_date' => '2026-06-22',
                'quantity' => 1,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
    }

    private function useCart(string $activity, Cart $cart): void
    {
        $line = $cart->items()->firstOrFail();

        match ($activity) {
            'add' => $this->addToCart(),
            'update' => $this->actingAsTenantCustomer()
                ->patch(route('cart.update', $line), ['quantity' => 2])
                ->assertRedirect(route('cart.show')),
            'remove' => $this->actingAsTenantCustomer()
                ->delete(route('cart.remove', $line))
                ->assertRedirect(route('cart.show')),
            'checkout' => $this->actingAsTenantCustomer()
                ->get(route('checkout.show'))
                ->assertOk(),
        };
    }

    /**
     * @return array<string, array{string}>
     */
    public static function activities(): array
    {
        return [
            'adding a product' => ['add'],
            'changing a quantity' => ['update'],
            'removing a line' => ['remove'],
            'opening the checkout' => ['checkout'],
        ];
    }

    #[DataProvider('activities')]
    public function test_using_the_cart_restarts_its_thirty_minutes(string $activity): void
    {
        $cart = $this->cartWithTwoLines();
        // Already opened once: only the first visit to the checkout writes `checkout_started_at`.
        $cart->update(['checkout_started_at' => now()]);

        $this->travel(20)->minutes();
        $this->useCart($activity, $cart);

        // 40 minutes after the cart was created, 20 after it was last used.
        $this->travel(20)->minutes();
        $this->runAbandonmentJob();

        $this->assertSame('active', $cart->fresh()->status);
        Queue::assertNotPushed(IngestAnalyticsEventsJob::class);
    }

    #[DataProvider('activities')]
    public function test_a_break_is_counted_and_the_customer_keeps_the_cart(string $activity): void
    {
        $cart = $this->cartWithTwoLines();
        $cart->update(['checkout_started_at' => now()]);

        $this->travel(20)->minutes();
        $this->useCart($activity, $cart);
        $lines = $cart->items()->pluck('quantity', 'id')->all();
        $lastUse = (string) $cart->fresh()->updated_at;

        $this->travel(31)->minutes();
        $this->runAbandonmentJob();

        $cart->refresh();
        $this->assertSame('active', $cart->status);
        $this->assertSame(1, (int) $cart->active_slot);
        $this->assertNotNull($cart->abandoned_at);
        $this->assertSame($lastUse, (string) $cart->updated_at, 'counting a break is not using the cart');
        $this->assertSame($lines, $cart->items()->pluck('quantity', 'id')->all());
        Queue::assertPushed(IngestAnalyticsEventsJob::class, 1);
    }

    public function test_each_break_is_counted_once(): void
    {
        $cart = $this->cartWithTwoLines();

        $this->travel(31)->minutes();
        $this->runAbandonmentJob();
        $this->travel(5)->minutes();
        $this->runAbandonmentJob();
        $this->travel(2)->days();
        $this->runAbandonmentJob();
        Queue::assertPushed(IngestAnalyticsEventsJob::class, 1);

        $this->useCart('add', $cart);
        $this->travel(31)->minutes();
        $this->runAbandonmentJob();
        $this->runAbandonmentJob();
        Queue::assertPushed(IngestAnalyticsEventsJob::class, 2);
    }

    /** Used within the very second in which its previous break was counted: the next break is still a break. */
    public function test_a_break_after_a_use_in_the_same_second_is_counted(): void
    {
        $this->freezeSecond();
        $cart = $this->cartWithTwoLines();

        $this->travel(31)->minutes();
        $this->runAbandonmentJob();
        $this->useCart('add', $cart);
        $this->travel(31)->minutes();
        $this->runAbandonmentJob();

        Queue::assertPushed(IngestAnalyticsEventsJob::class, 2);
    }

    public function test_the_cart_waits_for_days_also_after_logging_out(): void
    {
        $cart = $this->cartWithTwoLines();
        $this->actingAsTenantCustomer()->get(route('cart.show'))->assertOk();
        $this->travel(31)->minutes();
        $this->runAbandonmentJob();
        $this->post(route('logout'));
        $this->assertGuest();

        $this->travel(6)->days();
        $this->runAbandonmentJob();
        $this->artisan('carts:delete-expired')->assertSuccessful();

        $this->actingAsTenantCustomer()->get(route('cart.show'))
            ->assertOk()
            ->assertViewHas('cart', fn (Cart $shown): bool => $shown->is($cart) && $shown->items->count() === 2);
    }

    public function test_a_customer_who_keeps_adding_products_for_two_hours_keeps_every_line(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->addToCart();
            $this->travel(20)->minutes();
            $this->runAbandonmentJob();
        }

        $cart = Cart::query()->sole();

        $this->assertSame('active', $cart->status);
        $this->assertSame(6, $cart->items()->count());
        Queue::assertNotPushed(IngestAnalyticsEventsJob::class);
    }

    /**
     * The scheduler can fire inside the customer's own request: after the cart was found, before the line is written.
     */
    public function test_the_job_running_in_the_middle_of_an_add_does_not_take_the_cart_away(): void
    {
        $cart = $this->cartWithTwoLines();
        $this->travel(45)->minutes();

        $this->app->bind(CartService::class, fn ($app) => new class($app->make(RentalAvailabilityService::class), $app->make(SettingsManager::class), $app->make(LocationContext::class)) extends CartService
        {
            public function addItem(Cart $cart, Service $service, Carbon $start, Carbon $end, int $quantity, ?int $locationId = null): CartItem
            {
                app()->call([new MarkCartsAbandonedJob, 'handle']);

                return parent::addItem($cart, $service, $start, $end, $quantity, $locationId);
            }
        });

        $this->addToCart();

        $this->assertSame('active', $cart->fresh()->status);
        $this->assertSame(3, $cart->items()->count());
        $this->assertNull($cart->fresh()->abandoned_at);
        Queue::assertNotPushed(IngestAnalyticsEventsJob::class);
    }

    public function test_the_job_running_while_the_order_is_placed_does_not_take_the_cart_away(): void
    {
        $cart = $this->cartWithTwoLines();
        app('request')->attributes->set('tenant', $this->org);
        app(SettingsManager::class)->set('checkout.settlement_offline_enabled', true);
        app('request')->attributes->remove('tenant');
        $this->travel(33)->minutes();

        $this->app->bind(CartService::class, fn ($app) => new class($app->make(RentalAvailabilityService::class), $app->make(SettingsManager::class), $app->make(LocationContext::class)) extends CartService
        {
            public function convertToOrder(Cart $cart, array $checkoutData): Order
            {
                app()->call([new MarkCartsAbandonedJob, 'handle']);

                return parent::convertToOrder($cart, $checkoutData);
            }
        });

        $this->actingAsTenantCustomer()
            ->post(route('checkout.submit'), [
                'customer_type' => 'natural_person',
                'settlement_method' => 'offline',
                'customer_first_name' => 'Jan',
                'customer_last_name' => 'Kowalski',
                'customer_email' => 'jan.kowalski@test.pl',
                'customer_phone' => '500100200',
                'customer_pesel' => '44051401458',
                'customer_street' => 'Marszałkowska',
                'customer_building' => '1',
                'customer_city' => 'Warszawa',
                'customer_postal_code' => '00-001',
                'invoice_requested' => false,
                'terms_accepted' => true,
                'rodo_accepted' => true,
                'withdrawal_exclusion_accepted' => true,
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('converted', $cart->fresh()->status);
        $this->assertNull($cart->fresh()->abandoned_at);
        $this->assertDatabaseHas('orders', ['cart_id' => $cart->id, 'user_id' => $this->user->id]);
    }

    public function test_an_add_refused_for_lack_of_stock_also_counts_as_using_the_cart(): void
    {
        $cart = $this->cartWithTwoLines();
        $this->travel(20)->minutes();

        $this->actingAsTenantCustomer()
            ->post(route('cart.add'), [
                'service_id' => $this->service->id,
                'start_date' => '2026-06-20',
                'end_date' => '2026-06-22',
                'quantity' => 51,
            ])
            ->assertSessionHasErrorsIn('availability');

        $this->travel(20)->minutes();
        $this->runAbandonmentJob();

        $this->assertSame('active', $cart->fresh()->status);
        $this->assertSame(2, $cart->items()->count());
        Queue::assertNotPushed(IngestAnalyticsEventsJob::class);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function changesDuringTheJob(): array
    {
        return [
            'the customer used the cart' => [['updated_at' => '2026-06-01 10:45:00'], 'active'],
            'the status changed within the same second' => [['status' => 'converted', 'active_slot' => null], 'converted'],
            'the customer placed the order' => [['updated_at' => '2026-06-01 10:45:00', 'status' => 'converted', 'active_slot' => null], 'converted'],
        ];
    }

    /**
     * The job reads carts in batches of 100 and marks them one by one, so a cart can change after it was read.
     *
     * @param  array<string, mixed>  $change
     */
    #[DataProvider('changesDuringTheJob')]
    public function test_a_cart_used_after_the_job_read_it_is_not_abandoned(array $change, string $expectedStatus): void
    {
        $cart = $this->cartWithTwoLines();
        $this->travel(45)->minutes();

        $changed = false;
        Cart::retrieved(function (Cart $read) use ($cart, $change, &$changed): void {
            if (! $changed && $read->is($cart)) {
                $changed = true;
                DB::table('carts')->where('id', $cart->id)->update($change);
            }
        });

        $this->runAbandonmentJob();

        $this->assertTrue($changed, 'the job never read the cart, so this test proves nothing');
        $this->assertDatabaseHas('carts', ['id' => $cart->id, 'status' => $expectedStatus, 'abandoned_at' => null]);
        Queue::assertNotPushed(IngestAnalyticsEventsJob::class);
    }
}
