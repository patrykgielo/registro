<?php

declare(strict_types=1);

namespace Tests\Feature\Cart;

use App\Http\Middleware\ResolveTenant;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Location;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Service;
use App\Models\ServiceLocationStock;
use App\Models\User;
use App\Services\Payment\Przelewy24Service;
use App\Support\LocationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * ClickUp 123k99d4wqp: the company switches a branch off while a customer's cart is to be picked up there. The cart
 * says so at once and lets the customer choose another branch, also when only one is left (no switcher then).
 */
class SwitchedOffBranchCartTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $user;

    private Service $service;

    private Location $closed;

    private Location $open;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([ThrottleRequests::class]);

        config([
            'przelewy24.merchant_id' => 12345,
            'przelewy24.reports_key' => 'reports-key',
            'przelewy24.crc' => 'crc-value',
        ]);

        $this->org = Organization::factory()->equipmentRental()->create();
        $this->user = User::factory()->create();
        // Before the branches: a new branch gets stock rows for the products that already exist.
        $this->service = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'price_per_day' => 100,
        ]);

        [$this->closed, $this->open] = [$this->branch('Południe'), $this->branch('Północ')];
    }

    private function branch(string $name, int $stock = 5): Location
    {
        $location = Location::factory()->for($this->org, 'organization')->create(['name' => $name, 'is_active' => true]);

        ServiceLocationStock::withoutGlobalScope('organization')->updateOrCreate(
            ['service_id' => $this->service->id, 'location_id' => $location->id],
            ['organization_id' => $this->org->id, 'quantity' => $stock, 'is_active' => true]
        );

        return $location;
    }

    private function cartIn(Location $location, int $quantity = 1, bool $empty = false): Cart
    {
        $cart = Cart::factory()->active()->create([
            'user_id' => $this->user->id,
            'organization_id' => $this->org->id,
            'location_id' => $location->id,
        ]);

        if (! $empty) {
            CartItem::factory()->create([
                'cart_id' => $cart->id,
                'service_id' => $this->service->id,
                'location_id' => $location->id,
                'start_date' => now()->addDay()->toDateString(),
                'end_date' => now()->addDays(3)->toDateString(),
                'quantity' => $quantity,
                'rental_days' => 3,
                'unit_price' => 100.00,
                'total_price' => 300.00 * $quantity,
            ]);
        }

        return $cart;
    }

    private function asCustomer(): static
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

    private function choose(Location $location, bool $confirmed): TestResponse
    {
        return $this->asCustomer()->post(route('location.select'), [
            'location_id' => $location->id,
            'redirect_to' => route('cart.show'),
            'confirmed' => $confirmed,
        ]);
    }

    private function addProduct(): TestResponse
    {
        return $this->asCustomer()->post(route('cart.add'), [
            'service_id' => $this->service->id,
            'start_date' => now()->addDays(10)->toDateString(),
            'end_date' => now()->addDays(11)->toDateString(),
            'quantity' => 1,
        ]);
    }

    /** @return array<string, mixed> */
    private function checkoutPayload(): array
    {
        return [
            'customer_type' => 'natural_person',
            'settlement_method' => 'online',
            'customer_first_name' => 'Jan',
            'customer_last_name' => 'Kowalski',
            'customer_email' => 'jan.kowalski@test.pl',
            'customer_phone' => '500100200',
            'customer_pesel' => '44051401458',
            'customer_street' => 'Marszałkowska',
            'customer_building' => '1',
            'customer_city' => 'Warszawa',
            'customer_postal_code' => '00-001',
            'terms_accepted' => true,
            'rodo_accepted' => true,
            'withdrawal_exclusion_accepted' => true,
        ];
    }

    /** @return array<string, array{int}> */
    public static function otherOpenBranches(): array
    {
        return ['one branch left, no switcher on the site' => [0], 'two branches left' => [1]];
    }

    #[DataProvider('otherOpenBranches')]
    public function test_the_customer_chooses_another_branch_in_the_cart_and_orders_there(int $more): void
    {
        $extra = $more === 1 ? $this->branch('Zachód') : null;
        $foreign = Location::factory()->for(Organization::factory()->equipmentRental(), 'organization')->create(['name' => 'Obcy oddział', 'is_active' => true]);
        $cart = $this->cartIn($this->closed);
        $this->closed->update(['is_active' => false]);

        $page = $this->asCustomer()->get(route('cart.show'));

        $page->assertOk()
            ->assertSee(__('cart.branch_closed.title', ['name' => 'Południe']))
            ->assertSee('data-branch-choice="'.$this->open->id.'"', false)
            ->assertDontSee('data-branch-choice="'.$this->closed->id.'"', false)
            ->assertDontSee('data-branch-choice="'.$foreign->id.'"', false)
            ->assertDontSee('href="'.route('checkout.show').'"', false);

        if ($extra !== null) {
            $page->assertSee('data-branch-choice="'.$extra->id.'"', false);
        }

        $this->choose($this->open, confirmed: false)->assertOk()->assertSee(__('cart.location_change.title'));
        $this->assertSame($this->closed->id, $cart->fresh()->location_id);

        $this->choose($this->open, confirmed: true)->assertRedirect(route('cart.show'));

        $this->asCustomer()->get(route('cart.show'))
            ->assertDontSee(__('cart.branch_closed.choose'))
            ->assertSee('href="'.route('checkout.show').'"', false);
        $this->asCustomer()->get(route('checkout.show'))->assertOk();

        $this->mock(Przelewy24Service::class, function ($mock): void {
            $mock->shouldReceive('registerTransaction')->once()->andReturn('https://sandbox.przelewy24.pl/trnRequest/TOKEN');
        });
        $this->asCustomer()->post(route('checkout.submit'), $this->checkoutPayload())->assertSessionHasNoErrors();

        $order = Order::withoutGlobalScope('organization')->sole();
        $this->assertSame($this->open->id, $order->pickup_location_id);
        $this->assertSame([$this->open->id], $order->items->pluck('location_id')->all());
    }

    public function test_the_checkout_is_closed_until_a_branch_is_chosen(): void
    {
        $this->cartIn($this->closed);
        $this->closed->update(['is_active' => false]);

        $this->asCustomer()->get(route('checkout.show'))->assertRedirect(route('cart.show'));
        $this->asCustomer()->post(route('checkout.submit'), $this->checkoutPayload())->assertSessionHasErrors('pickup_location_id');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_a_line_is_not_judged_by_the_stock_of_the_closed_branch(): void
    {
        $this->cartIn($this->closed);
        $this->closed->update(['is_active' => false]);
        ServiceLocationStock::withoutGlobalScope('organization')->where('location_id', $this->closed->id)->update(['quantity' => 0]);

        $this->asCustomer()->get(route('cart.show'))
            ->assertSee(__('cart.branch_closed.choose'))
            ->assertDontSee(__('cart.line.unavailable'))
            ->assertDontSee(__('cart.blocked_title'));
    }

    public function test_a_product_is_not_added_to_a_cart_of_the_closed_branch(): void
    {
        $cart = $this->cartIn($this->closed);
        $this->closed->update(['is_active' => false]);

        $this->asCustomer()->post(route('cart.add'), [
            'service_id' => $this->service->id,
            'start_date' => now()->addDays(10)->toDateString(),
            'end_date' => now()->addDays(11)->toDateString(),
            'quantity' => 1,
        ])
            ->assertRedirect(route('cart.show'))
            ->assertSessionHas('info', __('cart.branch_closed.not_added'));

        $this->assertSame(1, $cart->items()->count());
    }

    public function test_an_empty_cart_of_the_closed_branch_moves_by_itself(): void
    {
        $cart = $this->cartIn($this->closed, empty: true);
        $this->closed->update(['is_active' => false]);

        $this->asCustomer()->post(route('cart.add'), [
            'service_id' => $this->service->id,
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDays(2)->toDateString(),
            'quantity' => 1,
        ])->assertSessionHasNoErrors();

        $this->assertSame($this->open->id, $cart->fresh()->location_id);
        $this->assertSame([$this->open->id], $cart->items()->pluck('location_id')->all());
    }

    public function test_an_empty_cart_waits_for_a_choice_when_two_branches_are_left(): void
    {
        $other = $this->branch('Zachód');
        $cart = $this->cartIn($this->closed, empty: true);
        $this->closed->update(['is_active' => false]);

        $this->asCustomer()->get(route('cart.show'))
            ->assertSee(__('cart.branch_closed.choose_empty'))
            ->assertSee('data-branch-choice="'.$this->open->id.'"', false)
            ->assertSee('data-branch-choice="'.$other->id.'"', false);
        $this->addProduct()->assertRedirect(route('cart.show'))->assertSessionHas('info', __('cart.branch_closed.not_added'));
        $this->assertSame(0, $cart->items()->count());

        $this->choose($other, confirmed: false)->assertRedirect(route('cart.show'));
        $this->addProduct()->assertSessionHas('success');

        $this->assertSame([$other->id], $cart->items()->pluck('location_id')->all());
    }

    public function test_an_empty_cart_keeps_a_branch_when_branches_are_switched_off_one_after_another(): void
    {
        $second = $this->branch('Zachód');
        $cart = $this->cartIn($this->closed, empty: true);
        $this->closed->update(['is_active' => false]);
        $this->asCustomer()->get(route('cart.show'))->assertOk();
        $second->update(['is_active' => false]);
        // Remembered for one request; both requests of this test run in one application.
        $this->app->make(LocationContext::class)->refresh();

        $this->addProduct()->assertSessionHas('success');

        $this->assertSame($this->open->id, $cart->fresh()->location_id);
        $this->assertSame([$this->open->id], $cart->items()->pluck('location_id')->all());
    }

    public function test_an_empty_cart_without_a_branch_takes_the_only_one(): void
    {
        $cart = $this->cartIn($this->closed, empty: true);
        $cart->update(['location_id' => null]);
        $this->closed->update(['is_active' => false]);

        $this->addProduct()->assertSessionHas('success');

        $this->assertSame($this->open->id, $cart->fresh()->location_id);
    }

    public function test_a_line_whose_dates_have_passed_is_still_marked(): void
    {
        $this->cartIn($this->closed)->items()->update(['start_date' => now()->subDay()->toDateString()]);
        $this->closed->update(['is_active' => false]);

        $this->asCustomer()->get(route('cart.show'))
            ->assertSee(__('cart.branch_closed.choose'))
            ->assertSee(__('cart.blocked_title'));
    }

    public function test_a_form_sent_from_an_old_tab_says_that_nothing_was_ordered(): void
    {
        $this->cartIn($this->closed);
        $this->closed->update(['is_active' => false]);

        $this->asCustomer()->from(route('checkout.show'))->followingRedirects()
            ->post(route('checkout.submit'), $this->checkoutPayload())
            ->assertSee(__('cart.branch_closed.not_ordered'));

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_the_name_of_the_branch_is_printed_as_text(): void
    {
        $this->cartIn($this->closed);
        $this->closed->update(['is_active' => false, 'name' => '<script>alert(1)</script>']);

        $this->asCustomer()->get(route('cart.show'))->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_a_line_can_be_lowered_and_removed_but_not_raised_in_the_closed_branch(): void
    {
        $item = $this->cartIn($this->closed, quantity: 2)->items()->sole();
        $this->closed->update(['is_active' => false]);

        $this->asCustomer()->patch(route('cart.update', $item), ['quantity' => 3])
            ->assertRedirect(route('cart.show'))
            ->assertSessionHas('info', __('cart.branch_closed.not_increased'));
        $this->assertSame(2, $item->fresh()->quantity);

        $this->asCustomer()->patch(route('cart.update', $item), ['quantity' => 1])->assertSessionHasNoErrors();
        $this->assertSame(1, $item->fresh()->quantity);

        $this->asCustomer()->delete(route('cart.remove', $item))->assertRedirect(route('cart.show'));
        $this->assertNull($item->fresh());
    }

    public function test_an_open_branch_shows_no_notice(): void
    {
        $this->cartIn($this->open);
        $this->closed->update(['is_active' => false]);

        $this->asCustomer()->get(route('cart.show'))
            ->assertDontSee(__('cart.branch_closed.choose'))
            ->assertSee('href="'.route('checkout.show').'"', false);
    }
}
