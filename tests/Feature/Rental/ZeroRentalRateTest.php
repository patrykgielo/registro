<?php

declare(strict_types=1);

namespace Tests\Feature\Rental;

use App\Http\Middleware\ResolveTenant;
use App\Models\CartItem;
use App\Models\Organization;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A rental whose weekly or long-rental rate is stored as 0 or below was rented for free: the decimal:2 cast
 * hands back "0.00", which PHP treats as true. Such a rate now means "none" on the page and in the cart.
 */
class ZeroRentalRateTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([ThrottleRequests::class]);

        $this->org = Organization::factory()->equipmentRental()->create();
    }

    private function product(int|float|null $long, int|float|null $weekly): Service
    {
        return Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'name' => 'Agregat testowy',
            'slug' => 'agregat-testowy',
            'quantity_total' => 3,
            'price' => 130,
            'price_per_day' => 130,
            'price_per_hour' => null,
            'price_per_week' => $weekly,
            'price_per_day_long' => $long,
            'price_threshold_days' => 3,
            'deposit_amount' => null,
            'price_on_request' => false,
        ]);
    }

    private function actingAsTenant(): static
    {
        $this->app->bind(ResolveTenant::class, function () {
            return new class($this->org)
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

    /** @return array<string, array{0: int}> */
    public static function ratesThatMeanNone(): array
    {
        return ['zero' => [0], 'negative' => [-5]];
    }

    #[DataProvider('ratesThatMeanNone')]
    public function test_adding_such_a_product_to_the_cart_charges_the_daily_rate(int $rate): void
    {
        $service = $this->product($rate, $rate);

        $this->actingAs(User::factory()->create())
            ->actingAsTenant()
            ->post(route('cart.add'), [
                'service_id' => $service->id,
                'start_date' => now()->addDay()->toDateString(),
                'end_date' => now()->addDays(8)->toDateString(),
                'quantity' => 1,
            ])
            ->assertRedirect()
            ->assertSessionDoesntHaveErrors();

        $item = CartItem::where('service_id', $service->id)->sole();
        $this->assertSame(8, $item->rental_days);
        $this->assertSame(1040.0, (float) $item->total_price);
    }

    #[DataProvider('ratesThatMeanNone')]
    public function test_the_product_page_prints_no_box_for_such_a_rate(int $rate): void
    {
        $service = $this->product($rate, $rate);

        $response = $this->actingAsTenant()->get($service->publicUrl(false));

        $response->assertOk()
            ->assertDontSee(__('services.show.from_days', ['days' => 3]))
            ->assertDontSee(__('services.show.per_week'))
            ->assertSee('pricePerDayLong: 0,', false)
            ->assertSee('pricePerWeek: 0,', false);
        $this->assertDoesNotMatchRegularExpression('/>\s*-?[05]\x{00A0}?\s?zł\s*</u', $response->getContent());
    }

    public function test_the_product_page_still_prints_the_boxes_of_real_rates(): void
    {
        $service = $this->product(90, 600);

        $this->actingAsTenant()->get($service->publicUrl(false))
            ->assertOk()
            ->assertSee(__('services.show.from_days', ['days' => 3]))
            ->assertSee(__('services.show.per_week'))
            ->assertSee('pricePerDayLong: 90,', false)
            ->assertSee('pricePerWeek: 600,', false);
    }
}
