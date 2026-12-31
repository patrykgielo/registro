<?php

declare(strict_types=1);

namespace Tests\Feature\Cart;

use App\Http\Middleware\ResolveTenant;
use App\Jobs\IngestAnalyticsEventsJob;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Location;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organization;
use App\Models\Service;
use App\Models\ServiceLocationStock;
use App\Models\User;
use App\Support\Settings\SettingsManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A cart may wait for days (ClickUp 123k99d4v01), so the cart step itself tells the customer what can no longer be
 * ordered and what changed its price. Nothing is removed for the customer, and the checkout does not open until
 * every line can be ordered.
 */
class CartStepChecksTest extends TestCase
{
    use RefreshDatabase;

    private const UNAVAILABLE = 'W tym terminie nie ma już wolnych sztuk. Usuń tę pozycję z koszyka, aby przejść do kasy.';

    private const DATES_PASSED = 'Początek tego terminu już minął. Usuń tę pozycję z koszyka, aby przejść do kasy.';

    private const BLOCKED = 'Aby przejść do kasy, popraw lub usuń oznaczone pozycje.';

    private Organization $org;

    private User $user;

    private Cart $cart;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([ThrottleRequests::class]);
        Queue::fake([IngestAnalyticsEventsJob::class]);
        $this->travelTo(Carbon::parse('2026-06-01 10:00:00'));

        $this->org = Organization::factory()->equipmentRental()->create();
        $this->user = User::factory()->create();
        $this->cart = Cart::factory()->active()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->user->id,
        ]);

        app('request')->attributes->set('tenant', $this->org);
        app(SettingsManager::class)->set('checkout.settlement_offline_enabled', true);
        app('request')->attributes->remove('tenant');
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

    private function product(string $name, int $stock = 1): Service
    {
        return Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'name' => $name,
            'quantity_total' => $stock,
            'price_per_day' => 100,
            'price_per_week' => null,
        ]);
    }

    private function line(Service $service, int $quantity = 1, string $start = '2026-06-10', string $end = '2026-06-12'): CartItem
    {
        return CartItem::factory()->create([
            'cart_id' => $this->cart->id,
            'service_id' => $service->id,
            'quantity' => $quantity,
            'start_date' => $start,
            'end_date' => $end,
            'rental_days' => 3,
            'unit_price' => 100.00,
            'total_price' => 300.00 * $quantity,
            'price_snapshot' => ['unit' => 'daily', 'unit_price' => 100.0, 'total' => 300.0 * $quantity],
        ]);
    }

    private function someoneElseRents(Service $service, int $quantity = 1): void
    {
        $order = Order::factory()->paid()->create([
            'organization_id' => $this->org->id,
            'user_id' => User::factory()->create()->id,
        ]);
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'service_id' => $service->id,
            'quantity' => $quantity,
            'start_date' => '2026-06-10',
            'end_date' => '2026-06-12',
        ]);
    }

    private function cartPage(): string
    {
        return $this->asCustomer()->get(route('cart.show'))->assertOk()->getContent();
    }

    /** @param  array<string, mixed>  $changes */
    private function submit(array $changes = []): TestResponse
    {
        return $this->asCustomer()->post(route('checkout.submit'), array_merge([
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
        ], $changes));
    }

    private function assertCheckoutIsClosed(string $html): void
    {
        $this->assertStringContainsString(self::BLOCKED, $html);
        $this->assertStringNotContainsString('href="'.route('checkout.show').'"', $html);

        $this->asCustomer()->get(route('checkout.show'))->assertRedirect(route('cart.show'));
        $this->assertNull($this->cart->fresh()->checkout_started_at);
        Queue::assertNotPushed(IngestAnalyticsEventsJob::class);
    }

    private function assertCheckoutIsOpen(): void
    {
        $html = $this->cartPage();
        $this->assertStringNotContainsString(self::BLOCKED, $html);
        $this->assertStringContainsString('href="'.route('checkout.show').'"', $html);

        $this->asCustomer()->get(route('checkout.show'))->assertOk();
    }

    public function test_a_cart_without_problems_opens_the_checkout(): void
    {
        $this->line($this->product('Agregat'));

        $this->assertCheckoutIsOpen();
    }

    public function test_equipment_taken_by_someone_else_is_named_stays_in_the_cart_and_closes_the_checkout(): void
    {
        $taken = $this->product('Agregat');
        $takenLine = $this->line($taken);
        $this->line($this->product('Betoniarka'));
        $this->someoneElseRents($taken);

        $html = $this->cartPage();

        $this->assertSame(1, substr_count($html, self::UNAVAILABLE), 'only the line that cannot be ordered is marked');
        $this->assertCheckoutIsClosed($html);
        $this->assertSame(2, $this->cart->items()->count(), 'nothing is removed for the customer');

        $this->asCustomer()->delete(route('cart.remove', $takenLine))->assertRedirect(route('cart.show'));

        $this->assertCheckoutIsOpen();
    }

    public function test_when_fewer_pieces_are_left_the_customer_can_reduce_the_quantity(): void
    {
        $service = $this->product('Agregat', stock: 3);
        $line = $this->line($service, quantity: 3);
        $this->someoneElseRents($service);

        $html = $this->cartPage();
        $this->assertStringContainsString('W tym terminie dostępnych jest: 2 szt. Zmniejsz ilość albo usuń tę pozycję z koszyka, aby przejść do kasy.', $html);
        $this->assertCheckoutIsClosed($html);

        $this->asCustomer()->patch(route('cart.update', $line), ['quantity' => 2])->assertRedirect(route('cart.show'));

        $this->assertCheckoutIsOpen();
    }

    public function test_two_lines_that_together_exceed_the_stock_mark_only_the_second_one(): void
    {
        $service = $this->product('Agregat', stock: 2);
        $this->line($service);
        $second = $this->line($service);
        $service->update(['quantity_total' => 1]);

        $html = $this->cartPage();
        $this->assertSame(1, substr_count($html, self::UNAVAILABLE));
        $this->assertCheckoutIsClosed($html);

        $this->asCustomer()->delete(route('cart.remove', $second));

        $this->assertCheckoutIsOpen();
    }

    public function test_the_cart_reads_the_stock_of_its_own_branch(): void
    {
        $service = $this->product('Agregat', stock: 5);
        [$here, $there] = Location::factory()->count(2)->for($this->org, 'organization')->create();
        ServiceLocationStock::where('service_id', $service->id)->where('location_id', $here->id)->update(['quantity' => 0]);
        ServiceLocationStock::where('service_id', $service->id)->where('location_id', $there->id)->update(['quantity' => 5]);
        // The line still carries the other branch: the cart's own one decides, as when the order is placed.
        $this->line($service)->update(['location_id' => $there->id]);

        $this->cart->update(['location_id' => $here->id]);
        $this->assertCheckoutIsClosed($this->cartPage());

        $this->cart->update(['location_id' => $there->id]);
        $this->assertCheckoutIsOpen();
    }

    public function test_a_line_whose_dates_have_started_is_named_and_closes_the_checkout(): void
    {
        $this->line($this->product('Agregat'), start: '2026-06-01', end: '2026-06-03');
        $this->assertCheckoutIsOpen();
        $this->cart->update(['checkout_started_at' => null]);
        Queue::fake([IngestAnalyticsEventsJob::class]);

        $this->travelTo(Carbon::parse('2026-06-02 00:01:00'));

        $html = $this->cartPage();
        $this->assertSame(1, substr_count($html, self::DATES_PASSED));
        $this->assertCheckoutIsClosed($html);
        $this->assertSame(1, $this->cart->items()->count());
    }

    public function test_an_order_for_dates_that_have_started_is_refused_even_when_the_form_is_sent_directly(): void
    {
        $this->line($this->product('Agregat'), start: '2026-06-01', end: '2026-06-03');
        $this->travelTo(Carbon::parse('2026-06-02 00:01:00'));

        $this->submit()->assertRedirect(route('cart.show'));

        $this->assertSame(
            ['„Agregat” (01.06.2026–03.06.2026): początek tego terminu już minął. Usuń tę pozycję z koszyka.'],
            session('errors')->getBag('availability')->all(),
        );
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame('active', $this->cart->fresh()->status);
    }

    public function test_equipment_taken_while_the_form_was_open_sends_the_customer_back_to_the_cart(): void
    {
        $service = $this->product('Agregat');
        $this->line($service);
        $this->someoneElseRents($service);

        $this->submit()->assertRedirect(route('cart.show'));

        $this->assertStringContainsString('Agregat', session('errors')->getBag('availability')->first());
        $this->assertSame('active', $this->cart->fresh()->status);
    }

    public function test_the_cart_shows_the_current_price_and_says_what_it_was(): void
    {
        $service = $this->product('Agregat', stock: 5);
        $line = $this->line($service, quantity: 2);
        $service->update(['price_per_day' => 120]);

        $html = $this->cartPage();

        $this->assertStringContainsString("Cena tej pozycji zmieniła się. Poprzednio: 600,00\u{00A0}zł.", $html);
        $this->assertStringContainsString('720,00&nbsp;zł', $html);
        $line->refresh();
        $this->assertSame('720.00', $line->total_price);
        $this->assertSame('120.00', $line->unit_price);
        $this->assertSame('daily', $line->price_snapshot['unit']);

        // The way to the order: the checkout says it too, and so does the cart when the customer comes back to it.
        $this->asCustomer()->get(route('checkout.show'))
            ->assertOk()
            ->assertSee("„Agregat”: cena zmieniła się z 600,00\u{00A0}zł na 720,00\u{00A0}zł.", false);
        $this->assertStringContainsString('Cena tej pozycji zmieniła się', $this->cartPage());

        $this->submit(['shown_total' => '720.00'])->assertSessionHasNoErrors()->assertSessionMissing('cart_price_changes');
        $this->assertSame('720.00', Order::query()->sole()->total_amount);
    }

    /** The cart opened in another tab stores the new price, so only the amount in the form tells what the customer saw. */
    public function test_an_order_is_not_placed_at_an_amount_the_form_did_not_show(): void
    {
        $service = $this->product('Agregat', stock: 5);
        $line = $this->line($service);
        $form = $this->asCustomer()->get(route('checkout.show'))->assertOk();
        $form->assertSee('name="shown_total" value="300.00"', false);

        $service->update(['price_per_day' => 120]);
        $this->cartPage();
        $this->assertSame('360.00', $line->fresh()->total_price);

        $this->submit(['shown_total' => '300.00', 'customer_first_name' => 'Janina'])->assertRedirect(route('checkout.show'));
        $this->assertDatabaseCount('orders', 0);

        $this->asCustomer()->get(route('checkout.show'))
            ->assertSee('Zamówienie nie zostało jeszcze złożone')
            ->assertSee("„Agregat”: cena zmieniła się z 300,00\u{00A0}zł na 360,00\u{00A0}zł.", false)
            ->assertSee('name="shown_total" value="360.00"', false)
            ->assertSee('Janina');

        // The same for a quantity changed in another tab.
        $this->patch(route('cart.update', $line), ['quantity' => 2]);
        $this->submit(['shown_total' => '360.00'])->assertRedirect(route('checkout.show'));
        $this->assertDatabaseCount('orders', 0);

        $this->submit(['shown_total' => '720.00'])->assertSessionHasNoErrors();
        $this->assertSame('720.00', Order::query()->sole()->total_amount);
    }

    /** The amount from the form is only compared: a lower one buys nothing cheaper. */
    public function test_an_amount_made_up_by_the_customer_places_no_order(): void
    {
        $this->line($this->product('Agregat'));

        $this->submit(['shown_total' => '1.00'])->assertRedirect(route('checkout.show'));
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_a_price_changed_on_a_line_with_too_many_pieces_is_said_once_the_line_fits(): void
    {
        $service = $this->product('Agregat', stock: 2);
        $line = $this->line($service, quantity: 2);
        $this->someoneElseRents($service);
        $service->update(['price_per_day' => 120]);
        $this->assertStringNotContainsString('Cena tej pozycji zmieniła się', $this->cartPage());

        $this->patch(route('cart.update', $line), ['quantity' => 1])->assertSessionHasNoErrors();

        $this->assertStringContainsString("Cena tej pozycji zmieniła się. Poprzednio: 300,00\u{00A0}zł.", $this->cartPage());
    }

    public function test_lines_of_one_product_can_be_reduced_one_by_one(): void
    {
        $service = $this->product('Agregat', stock: 2);
        $first = $this->line($service, quantity: 3);
        $second = $this->line($service, quantity: 1);
        $this->assertCheckoutIsClosed($this->cartPage());

        // Exactly what the message on the first line asks for, although both lines still need three pieces together.
        $this->patch(route('cart.update', $first), ['quantity' => 2])->assertSessionHasNoErrors();
        $this->assertSame(2, $first->fresh()->quantity);
        $this->assertCheckoutIsClosed($this->cartPage());

        $this->patch(route('cart.update', $second), ['quantity' => 2])->assertSessionHasErrorsIn('availability');
        $this->assertSame(1, $second->fresh()->quantity);

        $this->delete(route('cart.remove', $second));
        $this->assertCheckoutIsOpen();
    }

    public function test_a_line_whose_dates_have_started_does_not_stand_in_the_way_of_new_dates(): void
    {
        $service = $this->product('Agregat');
        $this->line($service, start: '2026-05-30', end: '2026-06-03');

        $this->asCustomer()->post(route('cart.add'), [
            'service_id' => $service->id, 'start_date' => '2026-06-02', 'end_date' => '2026-06-04', 'quantity' => 1,
        ])->assertSessionHasNoErrors();

        $this->assertSame(2, $this->cart->items()->count());
    }

    public function test_a_withdrawn_product_and_a_line_without_a_price_close_the_checkout(): void
    {
        $withdrawn = $this->product('Agregat');
        $line = $this->line($withdrawn);
        $withdrawn->update(['is_active' => false]);
        $html = $this->cartPage();
        $this->assertStringContainsString('Tej pozycji nie można teraz zamówić.', $html);
        $this->assertCheckoutIsClosed($html);
        $line->delete();

        $this->line($this->product('Wiertarka'))->update(['total_price' => 0]);
        $html = $this->cartPage();
        $this->assertStringContainsString('Cena tej pozycji jest nieaktualna.', $html);
        $this->assertCheckoutIsClosed($html);
    }

    public function test_changing_the_quantity_still_says_that_the_price_changed(): void
    {
        $service = $this->product('Agregat', stock: 5);
        $line = $this->line($service, quantity: 1);
        $service->update(['price_per_day' => 120]);

        $this->asCustomer()->patch(route('cart.update', $line), ['quantity' => 2])->assertRedirect(route('cart.show'));

        // The old price of the NEW quantity, so both amounts can be compared.
        $this->assertStringContainsString("Cena tej pozycji zmieniła się. Poprzednio: 600,00\u{00A0}zł.", $this->cartPage());
        $this->assertSame('720.00', $line->fresh()->total_price);
    }

    public function test_the_checkout_shows_the_current_price_and_says_what_it_was(): void
    {
        $service = $this->product('Agregat');
        $this->line($service);
        $service->update(['price_per_day' => 90]);

        $this->asCustomer()->get(route('checkout.show'))
            ->assertOk()
            ->assertSee("„Agregat”: cena zmieniła się z 300,00\u{00A0}zł na 270,00\u{00A0}zł.", false);
    }

    public function test_an_order_is_not_placed_at_a_price_the_company_no_longer_has(): void
    {
        $service = $this->product('Agregat');
        $this->line($service);
        $service->update(['price_per_day' => 120]);

        $this->submit(['customer_first_name' => 'Janina'])
            ->assertRedirect(route('checkout.show'))
            ->assertSessionHasInput('customer_first_name', 'Janina');
        $this->assertDatabaseCount('orders', 0);

        $this->asCustomer()->get(route('checkout.show'))
            ->assertOk()
            ->assertSee("„Agregat”: cena zmieniła się z 300,00\u{00A0}zł na 360,00\u{00A0}zł.", false)
            ->assertSee('Janina');

        $this->submit()->assertSessionHasNoErrors();
        $this->assertSame('360.00', Order::query()->sole()->total_amount);
    }

    public function test_a_price_change_does_not_hide_that_a_line_cannot_be_ordered(): void
    {
        $service = $this->product('Agregat');
        $this->line($service);
        $this->someoneElseRents($service);
        $service->update(['price_per_day' => 120]);

        $this->submit()->assertRedirect(route('cart.show'));

        $this->assertCount(1, session('errors')->getBag('availability')->all());
        $html = $this->cartPage();
        $this->assertStringContainsString(self::UNAVAILABLE, $html);
        $this->assertStringNotContainsString('Cena tej pozycji zmieniła się', $html, 'the line has to go, its price does not matter');
    }

    public function test_looking_at_the_cart_does_not_count_as_using_it(): void
    {
        $service = $this->product('Agregat');
        $this->line($service);
        $service->update(['price_per_day' => 120]);
        $this->travel(1)->hours();

        $this->cartPage();

        $this->assertSame('2026-06-01 10:00:00', $this->cart->fresh()->updated_at->toDateTimeString());
    }

    public function test_the_messages_are_shown_in_english(): void
    {
        $this->app->setLocale('en');
        $taken = $this->product('Generator');
        $this->line($taken);
        $this->line($this->product('Mixer'), start: '2026-05-30', end: '2026-06-01');
        $repriced = $this->product('Drill');
        $this->line($repriced);
        $this->someoneElseRents($taken);
        $repriced->update(['price_per_day' => 120]);

        $html = $this->cartPage();

        $this->assertStringContainsString('There are no pieces left for these dates.', $html);
        $this->assertStringContainsString('These dates have already started.', $html);
        $this->assertStringContainsString('The price of this item has changed.', $html);
        $this->assertStringContainsString('To go to checkout, correct or remove the marked items.', $html);
    }
}
