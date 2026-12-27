<?php

declare(strict_types=1);

namespace Tests\Feature\Cart;

use App\Enums\ServiceType;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Organization;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AddToCartTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([ThrottleRequests::class]);

        $this->org = Organization::factory()->equipmentRental()->create();
        $this->user = User::factory()->create();
    }

    /**
     * Bind a test double for ResolveTenant so that $org is always resolved
     * from request attributes — same pattern used throughout the project.
     */
    private function actingAsTenant(Organization $org): static
    {
        $this->app->bind(\App\Http\Middleware\ResolveTenant::class, function () use ($org) {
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

        return $this;
    }

    // -------------------------------------------------------------------------
    // Guest protection
    // -------------------------------------------------------------------------

    public function test_guest_is_redirected_to_login(): void
    {
        $service = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'quantity_total' => 5,
        ]);

        $response = $this->actingAsTenant($this->org)
            ->post(route('cart.add'), [
                'service_id' => $service->id,
                'start_date' => now()->addDay()->toDateString(),
                'end_date' => now()->addDays(3)->toDateString(),
                'quantity' => 1,
            ]);

        $response->assertRedirect(route('login'));
    }

    // -------------------------------------------------------------------------
    // Happy path
    // -------------------------------------------------------------------------

    public function test_authenticated_user_can_add_available_item_to_cart(): void
    {
        $service = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'quantity_total' => 5,
        ]);

        $startDate = now()->addDay()->toDateString();
        $endDate = now()->addDays(3)->toDateString();

        $response = $this->actingAs($this->user)
            ->actingAsTenant($this->org)
            ->post(route('cart.add'), [
                'service_id' => $service->id,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'quantity' => 1,
            ]);

        $response->assertRedirect();

        // SQLite stores date columns as "YYYY-MM-DD 00:00:00" — match on service_id + quantity only,
        // then verify the dates on the hydrated model to stay DB-agnostic.
        $this->assertDatabaseHas('cart_items', [
            'service_id' => $service->id,
            'quantity' => 1,
        ]);

        $item = \App\Models\CartItem::where('service_id', $service->id)->firstOrFail();
        $this->assertEquals($startDate, $item->start_date->toDateString());
        $this->assertEquals($endDate, $item->end_date->toDateString());
    }

    public function test_cart_item_is_linked_to_correct_user_cart(): void
    {
        $service = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'quantity_total' => 5,
        ]);

        $this->actingAs($this->user)
            ->actingAsTenant($this->org)
            ->post(route('cart.add'), [
                'service_id' => $service->id,
                'start_date' => now()->addDay()->toDateString(),
                'end_date' => now()->addDays(2)->toDateString(),
                'quantity' => 2,
            ]);

        $cart = Cart::where('user_id', $this->user->id)
            ->where('organization_id', $this->org->id)
            ->first();

        $this->assertNotNull($cart);
        $this->assertEquals(1, $cart->items()->count());
    }

    public function test_redirect_back_includes_success_flash(): void
    {
        $service = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'quantity_total' => 3,
        ]);

        $response = $this->actingAs($this->user)
            ->actingAsTenant($this->org)
            ->post(route('cart.add'), [
                'service_id' => $service->id,
                'start_date' => now()->addDay()->toDateString(),
                'end_date' => now()->addDay()->toDateString(),
                'quantity' => 1,
            ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');
    }

    // -------------------------------------------------------------------------
    // Quantity exceeds available stock
    // -------------------------------------------------------------------------

    public function test_quantity_exceeding_available_stock_returns_availability_error(): void
    {
        $service = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'quantity_total' => 2,
        ]);

        $response = $this->actingAs($this->user)
            ->actingAsTenant($this->org)
            ->post(route('cart.add'), [
                'service_id' => $service->id,
                'start_date' => now()->addDay()->toDateString(),
                'end_date' => now()->addDays(3)->toDateString(),
                'quantity' => 99, // vastly exceeds stock
            ]);

        $response->assertRedirect();

        // Availability lives in its own named error bag, not the default one —
        // see resources/views/layouts/app.blade.php and CartController::add().
        $response->assertSessionHasErrors([], null, 'availability');

        $this->assertDatabaseMissing('cart_items', [
            'service_id' => $service->id,
        ]);
    }

    /**
     * Equipment being unavailable is normal business reality, not a failed
     * form submission — it must never land in the default validation error
     * bag ($errors->any() / the "Wystąpiły błędy" panel).
     */
    public function test_availability_error_does_not_pollute_default_validation_error_bag(): void
    {
        $service = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'quantity_total' => 1,
        ]);

        $response = $this->actingAs($this->user)
            ->actingAsTenant($this->org)
            ->post(route('cart.add'), [
                'service_id' => $service->id,
                'start_date' => now()->addDay()->toDateString(),
                'end_date' => now()->addDays(3)->toDateString(),
                'quantity' => 5, // exceeds stock
            ]);

        $errors = session('errors');

        $this->assertNotNull($errors);
        $this->assertTrue($errors->getBag('availability')->any());
        $this->assertFalse($errors->getBag('default')->any(), 'Availability messages must not leak into the default error bag.');
    }

    // -------------------------------------------------------------------------
    // Validation failures
    // -------------------------------------------------------------------------

    public function test_start_date_in_the_past_fails_validation(): void
    {
        $service = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'quantity_total' => 5,
        ]);

        $response = $this->actingAs($this->user)
            ->actingAsTenant($this->org)
            ->post(route('cart.add'), [
                'service_id' => $service->id,
                'start_date' => now()->subDay()->toDateString(),
                'end_date' => now()->addDay()->toDateString(),
                'quantity' => 1,
            ]);

        $response->assertSessionHasErrors('start_date');

        $this->assertDatabaseMissing('cart_items', [
            'service_id' => $service->id,
        ]);
    }

    public function test_end_date_before_start_date_fails_validation(): void
    {
        $service = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'quantity_total' => 5,
        ]);

        $response = $this->actingAs($this->user)
            ->actingAsTenant($this->org)
            ->post(route('cart.add'), [
                'service_id' => $service->id,
                'start_date' => now()->addDays(5)->toDateString(),
                'end_date' => now()->addDays(3)->toDateString(), // before start
                'quantity' => 1,
            ]);

        $response->assertSessionHasErrors('end_date');
    }

    public function test_missing_service_id_fails_validation(): void
    {
        $response = $this->actingAs($this->user)
            ->actingAsTenant($this->org)
            ->post(route('cart.add'), [
                'start_date' => now()->addDay()->toDateString(),
                'end_date' => now()->addDays(3)->toDateString(),
                'quantity' => 1,
            ]);

        $response->assertSessionHasErrors('service_id');
    }

    public function test_quantity_zero_fails_validation(): void
    {
        $service = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'quantity_total' => 5,
        ]);

        $response = $this->actingAs($this->user)
            ->actingAsTenant($this->org)
            ->post(route('cart.add'), [
                'service_id' => $service->id,
                'start_date' => now()->addDay()->toDateString(),
                'end_date' => now()->addDays(3)->toDateString(),
                'quantity' => 0,
            ]);

        $response->assertSessionHasErrors('quantity');
    }

    public function test_nonexistent_service_id_fails_validation(): void
    {
        $response = $this->actingAs($this->user)
            ->actingAsTenant($this->org)
            ->post(route('cart.add'), [
                'service_id' => 999999,
                'start_date' => now()->addDay()->toDateString(),
                'end_date' => now()->addDays(3)->toDateString(),
                'quantity' => 1,
            ]);

        $response->assertSessionHasErrors('service_id');
    }

    // -------------------------------------------------------------------------
    // No tenant context — 404
    // -------------------------------------------------------------------------

    public function test_request_without_tenant_returns_404(): void
    {
        $service = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'quantity_total' => 5,
        ]);

        // No actingAsTenant — request attributes will have no tenant
        $response = $this->actingAs($this->user)
            ->post(route('cart.add'), [
                'service_id' => $service->id,
                'start_date' => now()->addDay()->toDateString(),
                'end_date' => now()->addDays(3)->toDateString(),
                'quantity' => 1,
            ]);

        $response->assertNotFound();
    }

    // -------------------------------------------------------------------------
    // What may enter a cart (Service::isOrderableOnline()) - the product page is not the guard
    // -------------------------------------------------------------------------

    private const NAMED_REFUSAL = '„Koparka”: tego produktu nie można teraz zamówić przez stronę. Skontaktuj się z wypożyczalnią.';

    private const NAMELESS_REFUSAL = 'Tego produktu nie można teraz zamówić przez stronę. Skontaktuj się z wypożyczalnią.';

    /**
     * `hidden` = the customer cannot see the product on the site: no name, and a redirect to the cart (its page is a 404).
     *
     * @return array<string, array{0: array<string, mixed>, 1: bool}>
     */
    public static function notOrderableProducts(): array
    {
        return [
            'inactive' => [['is_active' => false], true],
            'price on request' => [['price_on_request' => true], false],
            'zero daily price' => [['price_per_day' => 0], false],
            'negative daily price' => [['price_per_day' => -50], false],
            // Keeps a positive price_per_day, so only the type can refuse it.
            'time slot service' => [['service_type' => ServiceType::TimeSlot], true],
        ];
    }

    private function koparka(array $attributes = []): Service
    {
        return Service::factory()->itemRental()->create(array_merge([
            'organization_id' => $this->org->id,
            'name' => 'Koparka',
            'quantity_total' => 5,
        ], $attributes));
    }

    /** @return array<string, mixed> */
    private function addPayload(mixed $serviceId, mixed $quantity = 1): array
    {
        return [
            'service_id' => $serviceId,
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
            'quantity' => $quantity,
        ];
    }

    /** @param  array<string, mixed>  $attributes */
    #[DataProvider('notOrderableProducts')]
    public function test_a_product_that_cannot_be_ordered_is_not_added(array $attributes, bool $hidden): void
    {
        $service = $this->koparka($attributes);

        $response = $this->actingAs($this->user)
            ->actingAsTenant($this->org)
            ->from('/strona-produktu')
            ->post(route('cart.add'), $this->addPayload($service->id));

        $response->assertRedirect($hidden ? route('cart.show') : url('/strona-produktu'));
        $response->assertSessionMissing('success');
        $this->assertSame(
            [$hidden ? self::NAMELESS_REFUSAL : self::NAMED_REFUSAL],
            session('errors')->getBag('availability')->all()
        );
        $this->assertDatabaseCount('cart_items', 0);
    }

    public function test_the_refusal_of_a_hidden_product_is_visible_on_the_page_the_customer_lands_on(): void
    {
        $service = $this->koparka(['is_active' => false]);

        $this->actingAs($this->user)
            ->actingAsTenant($this->org)
            ->followingRedirects()
            ->post(route('cart.add'), $this->addPayload($service->id))
            ->assertOk()
            ->assertSee(self::NAMELESS_REFUSAL)
            ->assertDontSee('Koparka');
    }

    public function test_another_organizations_product_cannot_be_added(): void
    {
        $foreign = Service::factory()->itemRental()->create([
            'organization_id' => Organization::factory()->equipmentRental()->create()->id,
            'quantity_total' => 5,
        ]);

        $this->actingAs($this->user)
            ->actingAsTenant($this->org)
            ->post(route('cart.add'), [
                'service_id' => $foreign->id,
                'start_date' => now()->addDay()->toDateString(),
                'end_date' => now()->addDays(3)->toDateString(),
                'quantity' => 1,
            ])
            ->assertNotFound();

        $this->assertDatabaseCount('cart_items', 0);
    }

    public function test_quantity_is_not_changed_once_the_product_became_price_on_request(): void
    {
        $service = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'name' => 'Koparka',
            'quantity_total' => 5,
        ]);

        $this->actingAs($this->user)
            ->actingAsTenant($this->org)
            ->post(route('cart.add'), [
                'service_id' => $service->id,
                'start_date' => now()->addDay()->toDateString(),
                'end_date' => now()->addDays(3)->toDateString(),
                'quantity' => 1,
            ])
            ->assertSessionHas('success');

        $item = CartItem::where('service_id', $service->id)->firstOrFail();
        $totalBefore = $item->total_price;
        $service->update(['price_on_request' => true]);

        $response = $this->patch(route('cart.update', $item), ['quantity' => 2]);

        $response->assertRedirect();
        $this->assertSame(
            ['„Koparka”: tego produktu nie można teraz zamówić przez stronę. Skontaktuj się z wypożyczalnią.'],
            session('errors')->getBag('availability')->all()
        );
        $this->assertSame(1, $item->fresh()->quantity);
        $this->assertSame($totalBefore, $item->fresh()->total_price);
    }

    public function test_changing_the_quantity_of_a_deactivated_product_still_names_it(): void
    {
        $service = $this->koparka();
        $this->actingAs($this->user)->actingAsTenant($this->org)->post(route('cart.add'), $this->addPayload($service->id));
        $item = CartItem::where('service_id', $service->id)->firstOrFail();
        $service->update(['is_active' => false]);

        $this->patch(route('cart.update', $item), ['quantity' => 2])->assertRedirect();

        $this->assertSame([self::NAMED_REFUSAL], session('errors')->getBag('availability')->all());
        $this->assertSame(1, $item->fresh()->quantity);
    }

    // -------------------------------------------------------------------------
    // Notes on cart lines that checkout would refuse
    // -------------------------------------------------------------------------

    public function test_the_cart_page_marks_the_lines_checkout_would_refuse(): void
    {
        $notOrderable = 'Tej pozycji nie można teraz zamówić. Usuń ją z koszyka, aby złożyć zamówienie.';
        $stale = 'Cena tej pozycji jest nieaktualna. Usuń ją z koszyka i dodaj ponownie.';

        $cart = Cart::factory()->active()->create(['user_id' => $this->user->id, 'organization_id' => $this->org->id]);
        $line = fn (Service $service, float $total): CartItem => CartItem::factory()->create([
            'cart_id' => $cart->id, 'service_id' => $service->id, 'quantity' => 1, 'total_price' => $total,
        ]);
        $line($this->koparka(), 300);

        $page = fn () => $this->actingAs($this->user)->actingAsTenant($this->org)->get(route('cart.show'))->assertOk()->getContent();

        $html = $page();
        $this->assertStringNotContainsString($notOrderable, $html);
        $this->assertStringNotContainsString($stale, $html);

        $line($this->koparka(['name' => 'Agregat', 'slug' => 'agregat', 'is_active' => false]), 300);
        $line($this->koparka(['name' => 'Betoniarka', 'slug' => 'betoniarka']), 0);

        $html = $page();
        $this->assertSame(1, substr_count($html, $notOrderable));
        $this->assertSame(1, substr_count($html, $stale));
    }

    // -------------------------------------------------------------------------
    // Request shapes that must be validation errors, never a 500
    // -------------------------------------------------------------------------

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function malformedInput(): array
    {
        return [
            'array service_id' => ['service_id', [1]],
            'nested array service_id' => ['service_id', [['a' => 1]]],
            'text service_id' => ['service_id', 'abc'],
            'quantity above the limit' => ['quantity', 10000],
            'quantity beyond an integer' => ['quantity', '99999999999999999999'],
            'array quantity' => ['quantity', [1]],
        ];
    }

    #[DataProvider('malformedInput')]
    public function test_malformed_input_is_a_validation_error(string $field, mixed $value): void
    {
        $service = $this->koparka();

        $this->actingAs($this->user)
            ->actingAsTenant($this->org)
            ->post(route('cart.add'), array_merge($this->addPayload($service->id), [$field => $value]))
            ->assertRedirect()
            ->assertSessionHasErrors($field);

        $this->assertDatabaseCount('cart_items', 0);
    }

    public function test_the_largest_quantity_passes_validation(): void
    {
        $service = $this->koparka();

        $this->actingAs($this->user)
            ->actingAsTenant($this->org)
            ->post(route('cart.add'), $this->addPayload($service->id, 9999))
            ->assertSessionDoesntHaveErrors('quantity')
            ->assertSessionHasErrors([], null, 'availability'); // only the stock refuses it
    }

    public function test_the_quantity_change_has_the_same_upper_limit(): void
    {
        $service = $this->koparka();
        $this->actingAs($this->user)->actingAsTenant($this->org)->post(route('cart.add'), $this->addPayload($service->id));
        $item = CartItem::where('service_id', $service->id)->firstOrFail();

        $this->patch(route('cart.update', $item), ['quantity' => 10000])->assertSessionHasErrors('quantity');

        $this->assertSame(1, $item->fresh()->quantity);
    }
}
