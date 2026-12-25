<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * What a rental product page prints about price and ordering: nothing about the price of a "price on request"
 * product, no zero amounts, and the cart button only for a product Service::isOrderableOnline() accepts.
 */
class ProductPageOrderabilityTest extends TestCase
{
    use RefreshDatabase;

    private const REFUSAL = 'Tego produktu nie można teraz zamówić przez stronę. Skontaktuj się z wypożyczalnią.';

    /** Any amount printed with the currency, "0 zł" included. */
    private const AMOUNT = '/\\d[\\s\\x{00A0}]*(zł|PLN)/u';

    private Organization $org;

    private RentalCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);
        $this->withoutMiddleware([ThrottleRequests::class]);

        $this->org = Organization::factory()->equipmentRental()->create(['slug' => 'ceny', 'owner_id' => User::factory()]);
        $this->category = RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Sprzęt', 'slug' => 'sprzet', 'is_active' => true]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function product(string $slug, array $attributes = []): Service
    {
        return Service::factory()->itemRental()->create($attributes + [
            'organization_id' => $this->org->id,
            'rental_category_id' => $this->category->id,
            'name' => $slug,
            'slug' => $slug,
            'description' => null,
            'quantity_total' => 3,
            'price_per_day' => 1371,
            'price_per_hour' => null,
            'price_per_week' => null,
            'price_per_day_long' => null,
            'price_threshold_days' => null,
            'deposit_amount' => null,
        ]);
    }

    private function page(Service $service): string
    {
        return $this->get('http://ceny.registro.local'.$service->publicUrl(false))->assertOk()->getContent();
    }

    /** @return array<string, string> the amounts handed to the availability calendar script */
    private function scriptAmounts(string $html): array
    {
        preg_match_all('/(pricePerDay|pricePerDayLong|pricePerWeek|depositAmount):\\s+(-?[\\d.]+),/', $html, $found);

        $this->assertCount(4, $found[0]);

        return array_combine($found[1], $found[2]);
    }

    /** @return array<string, array{0: int}> */
    public static function dailyPricesOfAnOnRequestProduct(): array
    {
        return ['stored price 0' => [0], 'stored positive price' => [1371]];
    }

    #[DataProvider('dailyPricesOfAnOnRequestProduct')]
    public function test_a_price_on_request_product_page_prints_no_amount_at_all(int $price): void
    {
        $product = $this->product('glowny', [
            'price_on_request' => true,
            'price_per_day' => $price,
            'price_per_hour' => 57,
            'price_per_week' => 4321,
            'price_per_day_long' => 888,
            'price_threshold_days' => 5,
            'deposit_amount' => 987,
        ]);
        $this->product('powiazany-zero', ['price_on_request' => true, 'price_per_day' => 0]);
        $this->product('powiazany-drogi', ['price_on_request' => true, 'price_per_day' => 2468]);
        $this->actingAs(User::factory()->create());

        $html = $this->page($product);

        $this->assertDoesNotMatchRegularExpression(self::AMOUNT, $html);
        $this->assertSame(['pricePerDay' => '0', 'pricePerDayLong' => '0', 'pricePerWeek' => '0', 'depositAmount' => '0'], $this->scriptAmounts($html));
        $this->assertStringContainsString("dataset.servicePrice = '0'", $html);
        $this->assertSame(2, substr_count($html, 'Cena na zapytanie'), 'both related products say so');
        $this->assertStringNotContainsString(__('services.show.deposit'), $html);
        $this->assertStringNotContainsString(route('cart.add'), $html);
        $this->assertStringContainsString(__('services.show.ask_price'), $html);
        $this->assertStringNotContainsString(self::REFUSAL, $html);
    }

    public function test_a_product_stored_with_a_price_of_zero_has_no_cart_button(): void
    {
        $product = $this->product('bez-ceny', ['price_per_day' => 0, 'price_per_hour' => 0, 'deposit_amount' => 0]);
        $this->product('powiazany-zero', ['price_per_day' => 0]);

        $guest = $this->page($product);
        $this->assertStringContainsString(self::REFUSAL, $guest);
        $this->assertStringNotContainsString(__('services.show.login_to_book'), $guest);

        $this->actingAs(User::factory()->create());
        $html = $this->page($product);

        $this->assertStringContainsString(self::REFUSAL, $html);
        $this->assertStringNotContainsString(route('cart.add'), $html);
        $this->assertDoesNotMatchRegularExpression(self::AMOUNT, $html);
        $this->assertStringNotContainsString(__('services.show.deposit'), $html);
    }

    public function test_an_orderable_product_page_is_unchanged(): void
    {
        $product = $this->product('zwykly', ['price_per_hour' => 57, 'deposit_amount' => 987]);
        $this->product('powiazany', ['price_per_day' => 2468]);

        $guest = $this->page($product);
        $this->assertStringContainsString(__('services.show.login_to_book'), $guest);

        $this->actingAs(User::factory()->create());
        $html = $this->page($product);

        $this->assertStringContainsString('1 371 zł', $html);
        $this->assertStringContainsString('57 zł', $html);
        $this->assertStringContainsString('987 zł', $html);
        $this->assertStringContainsString(__('services.show.from_per_day', ['price' => '2 468']), $html);
        $this->assertSame(['pricePerDay' => '1371', 'pricePerDayLong' => '0', 'pricePerWeek' => '0', 'depositAmount' => '987'], $this->scriptAmounts($html));
        $this->assertStringContainsString("dataset.servicePrice = '1371'", $html);
        $this->assertStringContainsString(route('cart.add'), $html);
        $this->assertStringNotContainsString(self::REFUSAL, $html);
    }
}
