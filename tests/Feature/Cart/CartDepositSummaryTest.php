<?php

declare(strict_types=1);

namespace Tests\Feature\Cart;

use App\Http\Middleware\ResolveTenant;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Organization;
use App\Models\Service;
use App\Models\User;
use App\Services\Cart\CartService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The refundable deposit in the cart: the same amount the checkout shows and the order stores, never added to
 * the total, no line when there is nothing to deposit.
 */
class CartDepositSummaryTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $user;

    private Cart $cart;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->equipmentRental()->create();
        $this->user = User::factory()->create();
        $this->cart = Cart::factory()->active()->create([
            'user_id' => $this->user->id,
            'organization_id' => $this->org->id,
        ]);

        $this->actingAs($this->user);
        $this->actingAsTenant($this->org);
    }

    private function actingAsTenant(Organization $org): void
    {
        $this->app->bind(ResolveTenant::class, function () use ($org) {
            return new class($org)
            {
                public function __construct(private Organization $org) {}

                public function handle($request, $next)
                {
                    $request->attributes->set('tenant', $this->org);

                    return $next($request);
                }
            };
        });
    }

    private function addLine(float|int|null $deposit, int $quantity, float $total = 300.00, int $days = 3): CartItem
    {
        $service = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'deposit_amount' => $deposit,
            'quantity_total' => 20,
            // The page shows the current price, so the product has the rate this line was priced with.
            'price_per_day' => $total / ($days * $quantity),
        ]);

        return CartItem::factory()->create([
            'cart_id' => $this->cart->id,
            'service_id' => $service->id,
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDays($days)->toDateString(),
            'quantity' => $quantity,
            'rental_days' => $days,
            'unit_price' => $total / ($days * $quantity),
            'total_price' => $total,
        ]);
    }

    private function text(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);

        return (string) preg_replace('/[\s\x{00a0}]+/u', ' ', $text);
    }

    private function shownDeposit(string $html): ?string
    {
        $label = preg_quote(__('checkout.refundable_deposit').' '.__('checkout.at_pickup'), '/');

        return preg_match('/'.$label.' ([\d ]+,\d{2})/u', $this->text($html), $match) === 1 ? $match[1] : null;
    }

    public function test_the_cart_shows_the_deposit_of_several_lines_and_quantities(): void
    {
        $this->addLine(200, 3, 900.00);
        $this->addLine(550.50, 2, 600.00);
        $this->addLine(null, 4, 100.00, days: 1);

        $html = $this->get(route('cart.show'))->assertOk()->getContent();

        $this->assertSame('1 701,00', $this->shownDeposit($html));

        // Below the total and not part of it.
        $text = $this->text($html);
        $this->assertStringContainsString(__('cart.total').' 1 600,00', $text);
        $this->assertGreaterThan(
            strpos($text, __('cart.total').' 1 600,00'),
            strpos($text, __('checkout.refundable_deposit'))
        );
    }

    public function test_no_deposit_line_when_there_is_nothing_to_deposit(): void
    {
        $this->addLine(null, 2);
        $this->addLine(0, 1);

        $this->get(route('cart.show'))
            ->assertOk()
            ->assertDontSee(__('checkout.refundable_deposit'), false);
    }

    public function test_cart_checkout_and_order_agree_on_the_amount(): void
    {
        $this->addLine(200, 3, 900.00);
        $this->addLine(125.25, 1, 300.00);

        $inCart = $this->shownDeposit($this->get(route('cart.show'))->assertOk()->getContent());
        $inCheckout = $this->shownDeposit($this->get(route('checkout.show'))->assertOk()->getContent());

        $order = app(CartService::class)->convertToOrder($this->cart->fresh(), [
            'settlement_method' => 'online',
            'customer_first_name' => 'Jan',
            'customer_last_name' => 'Kowalski',
            'customer_email' => 'jan.kowalski@test.pl',
            'customer_phone' => '500100200',
        ]);

        $this->assertSame('725,25', $inCart);
        $this->assertSame($inCart, $inCheckout);
        $this->assertSame('725.25', (string) $order->deposit_amount);
        $this->assertSame('pending', $order->deposit_status);
    }

    public function test_a_line_without_a_service_counts_as_zero_and_the_sum_runs_no_query(): void
    {
        $this->addLine(200, 2);
        $orphan = $this->addLine(900, 5);

        $items = $this->cart->items()->with('service')->orderBy('id')->get();
        $items->firstWhere('id', $orphan->id)->setRelation('service', null);

        DB::enableQueryLog();
        $total = app(CartService::class)->depositTotal($items);

        $this->assertSame([], DB::getQueryLog());
        $this->assertSame(400.0, $total);
    }

    public function test_the_cart_page_query_count_does_not_grow_with_the_number_of_lines(): void
    {
        $this->addLine(200, 1);
        $this->get(route('cart.show'))->assertOk();
        $withOne = $this->queriesForCartPage();

        $this->addLine(100, 2);
        $this->addLine(50, 3, 900.00);
        $this->addLine(10, 1);
        $withFour = $this->queriesForCartPage();

        $this->assertSame($withOne, $withFour);
    }

    private function queriesForCartPage(): int
    {
        $this->app->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(route('cart.show'))->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
