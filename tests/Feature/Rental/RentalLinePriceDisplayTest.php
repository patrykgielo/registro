<?php

declare(strict_types=1);

namespace Tests\Feature\Rental;

use App\Filament\Resources\OrderResource\Pages\ViewOrder;
use App\Filament\Resources\OrderResource\RelationManagers\OrderItemsRelationManager;
use App\Http\Middleware\ResolveTenant;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\User;
use App\Services\Cart\CartService;
use App\Services\RentalAvailabilityService;
use App\Services\RentalExtensionService;
use App\Support\LocationContext;
use App\Support\Settings\SettingsManager;
use App\Support\Storefront\RentalLinePrice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * unit_price of a weekly line is the price of a WEEK. Every place that prints it has to say so.
 */
class RentalLinePriceDisplayTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private User $customer;

    private Service $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->equipmentRental()->create();
        $this->customer = User::factory()->create();
        // Today's rates on purpose differ from what the lines below were priced with: the wording must not read them.
        $this->service = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'quantity_total' => 20,
            'price_per_day' => 999.00,
            'price_per_week' => 6000.00,
        ]);

        // Only the wording of a stored line is tested here. Replacing an outdated price: CartStepChecksTest.
        $this->app->bind(CartService::class, fn ($app) => new class($app->make(RentalAvailabilityService::class), $app->make(SettingsManager::class), $app->make(LocationContext::class)) extends CartService
        {
            public function refreshPrices(Cart $cart): array
            {
                return [];
            }
        });

        $this->app->bind(ResolveTenant::class, fn () => new class($this->org)
        {
            public function __construct(private Organization $org) {}

            public function handle($request, $next)
            {
                $request->attributes->set('tenant', $this->org);

                return $next($request);
            }
        });
    }

    /**
     * @return array{0: string, 1: string} visible text and the screen reader text of the only cart line
     */
    private function cartLine(string $locale, ?string $unit, float $unitPrice, int $days, float $total, int $quantity = 1): array
    {
        app()->setLocale($locale);
        CartItem::query()->delete();

        $cart = Cart::query()->where('user_id', $this->customer->id)->first() ?? Cart::factory()->active()->create([
            'user_id' => $this->customer->id,
            'organization_id' => $this->org->id,
        ]);
        CartItem::factory()->create([
            'cart_id' => $cart->id,
            'service_id' => $this->service->id,
            'start_date' => Carbon::today()->addDay(),
            'end_date' => Carbon::today()->addDays($days),
            'rental_days' => $days,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'total_price' => $total,
            'price_snapshot' => $unit === null ? null : ['unit' => $unit, 'unit_price' => $unitPrice, 'total' => $total],
        ]);

        $html = $this->actingAs($this->customer)->get(route('cart.show'))->assertOk()->getContent();

        $this->assertSame(1, preg_match('~<p[^>]*data-line-price[^>]*>(.*?)</p>~s', $html, $paragraph));
        $this->assertSame(1, preg_match('~<span aria-hidden="true">(.*?)</span>~s', $paragraph[1], $visible));
        $this->assertSame(1, preg_match('~<span class="sr-only">(.*?)</span>~s', $paragraph[1], $spoken));

        return [$this->text($visible[1]), $this->text($spoken[1])];
    }

    /** Decoded text with ordinary white space collapsed; non-breaking spaces stay. */
    private function text(string $html): string
    {
        return trim(preg_replace('/[ \t\r\n]+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)));
    }

    /** "~" in the expectations below stands for a non-breaking space. */
    private function nbsp(string $text): string
    {
        return str_replace('~', "\u{00A0}", $text);
    }

    /**
     * @return array<string, array{0: string, 1: ?string, 2: float, 3: int, 4: float, 5: int, 6: string}>
     */
    public static function cartLines(): array
    {
        $cases = [
            'weekly exact' => ['weekly', 245.0, 7, 245.0, 1, '245,00~zł/tydzień × 1~tydzień', '245,00~PLN/week × 1~week'],
            'weekly with days left' => ['weekly', 245.0, 9, 355.0, 1, '245,00~zł/tydzień × 1~tydzień + 55,00~zł/dzień × 2~dni', '245,00~PLN/week × 1~week + 55,00~PLN/day × 2~days'],
            'weekly with one day left' => ['weekly', 245.0, 8, 300.0, 1, '245,00~zł/tydzień × 1~tydzień + 55,00~zł/dzień × 1~dzień', '245,00~PLN/week × 1~week + 55,00~PLN/day × 1~day'],
            'two weeks' => ['weekly', 245.0, 14, 490.0, 1, '245,00~zł/tydzień × 2~tygodnie', '245,00~PLN/week × 2~weeks'],
            'five weeks' => ['weekly', 245.0, 35, 1225.0, 1, '245,00~zł/tydzień × 5~tygodni', '245,00~PLN/week × 5~weeks'],
            'five days left' => ['weekly', 245.0, 12, 520.0, 1, '245,00~zł/tydzień × 1~tydzień + 55,00~zł/dzień × 5~dni', '245,00~PLN/week × 1~week + 55,00~PLN/day × 5~days'],
            'three pieces, weeks and days' => ['weekly', 245.0, 9, 1065.0, 3, '(245,00~zł/tydzień × 1~tydzień + 55,00~zł/dzień × 2~dni) × 3~szt.', '(245,00~PLN/week × 1~week + 55,00~PLN/day × 2~days) × 3~pcs'],
            'three pieces, whole weeks' => ['weekly', 245.0, 7, 735.0, 3, '245,00~zł/tydzień × 1~tydzień × 3~szt.', '245,00~PLN/week × 1~week × 3~pcs'],
            'three pieces, daily' => ['daily', 55.0, 7, 1155.0, 3, '55,00~zł/dzień × 7~dni × 3~szt.', '55,00~PLN/day × 7~days × 3~pcs'],
            'three pieces, one day' => ['daily', 55.0, 1, 165.0, 3, '55,00~zł/dzień × 3~szt.', '55,00~PLN/day × 3~pcs'],
            'left over days do not add up' => ['weekly', 245.0, 9, 355.01, 1, '245,00~zł/tydzień', '245,00~PLN/week'],
            'quantity does not divide' => ['weekly', 245.0, 9, 1000.0, 3, '245,00~zł/tydzień', '245,00~PLN/week'],
            'whole weeks do not add up' => ['weekly', 245.0, 14, 500.0, 1, '245,00~zł/tydzień', '245,00~PLN/week'],
            'nothing left for the extra days' => ['weekly', 245.0, 9, 245.0, 1, '245,00~zł/tydzień', '245,00~PLN/week'],
            'daily' => ['daily', 55.0, 7, 385.0, 1, '55,00~zł/dzień × 7~dni', '55,00~PLN/day × 7~days'],
            'daily, one day' => ['daily', 55.0, 1, 55.0, 1, '55,00~zł/dzień', '55,00~PLN/day'],
            'no snapshot' => [null, 55.0, 7, 770.0, 2, '55,00~zł/dzień × 7~dni × 2~szt.', '55,00~PLN/day × 7~days × 2~pcs'],
        ];

        $data = [];
        foreach ($cases as $name => [$unit, $price, $days, $total, $quantity, $pl, $en]) {
            $data["pl, {$name}"] = ['pl', $unit, $price, $days, $total, $quantity, $pl];
            $data["en, {$name}"] = ['en', $unit, $price, $days, $total, $quantity, $en];
        }

        return $data;
    }

    #[DataProvider('cartLines')]
    public function test_the_cart_says_what_the_unit_price_is_for(string $locale, ?string $unit, float $price, int $days, float $total, int $quantity, string $expected): void
    {
        [$visible] = $this->cartLine($locale, $unit, $price, $days, $total, $quantity);

        $this->assertSame($this->nbsp($expected), $visible);
    }

    public function test_screen_readers_get_the_multiplication_in_words(): void
    {
        [, $spoken] = $this->cartLine('pl', 'weekly', 245.0, 9, 355.0);
        $this->assertSame($this->nbsp('245,00~zł za tydzień, razy 1~tydzień, plus 55,00~zł za dzień, razy 2~dni'), $spoken);

        [, $spoken] = $this->cartLine('en', 'weekly', 245.0, 9, 355.0);
        $this->assertSame($this->nbsp('245,00~PLN per week, times 1~week, plus 55,00~PLN per day, times 2~days'), $spoken);

        [, $spoken] = $this->cartLine('pl', 'daily', 55.0, 7, 385.0);
        $this->assertSame($this->nbsp('55,00~zł za dzień, razy 7~dni'), $spoken);

        [, $spoken] = $this->cartLine('pl', 'weekly', 245.0, 9, 355.01);
        $this->assertSame($this->nbsp('245,00~zł za tydzień'), $spoken);
    }

    public function test_a_line_priced_by_the_engine_with_the_long_rental_daily_rate(): void
    {
        $service = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'price_per_day' => 55.00,
            'price_per_day_long' => 45.00,
            'price_threshold_days' => 7,
            'price_per_week' => 245.00,
        ]);
        $pricing = app(RentalAvailabilityService::class)->calculatePricing($service, 16, 2);
        $this->assertSame('weekly', $pricing['unit']);

        [$visible] = $this->cartLine('pl', $pricing['unit'], (float) $pricing['unit_price'], 16, (float) $pricing['total'], 2);

        $this->assertSame($this->nbsp('(245,00~zł/tydzień × 2~tygodnie + 45,00~zł/dzień × 2~dni) × 2~szt.'), $visible);
    }

    /**
     * @return array<string, array{0: string, 1: int, 2: string}>
     */
    public static function spokenPieces(): array
    {
        $sum = '245,00~zł za tydzień, razy 1~tydzień, plus 55,00~zł za dzień, razy 2~dni';
        $sumEn = '245,00~PLN per week, times 1~week, plus 55,00~PLN per day, times 2~days';

        return [
            'pl, one piece' => ['pl', 1, $sum],
            'pl, two pieces' => ['pl', 2, $sum.', to wszystko razy 2~sztuki'],
            'pl, five pieces' => ['pl', 5, $sum.', to wszystko razy 5~sztuk'],
            'en, one piece' => ['en', 1, $sumEn],
            'en, two pieces' => ['en', 2, $sumEn.', all of that times 2~pieces'],
        ];
    }

    #[DataProvider('spokenPieces')]
    public function test_screen_readers_hear_that_the_whole_sum_is_taken_per_piece(string $locale, int $quantity, string $expected): void
    {
        [, $spoken] = $this->cartLine($locale, 'weekly', 245.0, 9, 355.0 * $quantity, $quantity);

        $this->assertSame($this->nbsp($expected), $spoken);
    }

    public function test_screen_readers_hear_the_pieces_of_a_single_term_line(): void
    {
        [, $spoken] = $this->cartLine('pl', 'daily', 55.0, 7, 1155.0, 3);
        $this->assertSame($this->nbsp('55,00~zł za dzień, razy 7~dni, razy 3~sztuki'), $spoken);

        [, $spoken] = $this->cartLine('en', 'weekly', 245.0, 7, 1225.0, 5);
        $this->assertSame($this->nbsp('245,00~PLN per week, times 1~week, times 5~pieces'), $spoken);
    }

    /**
     * Runs the product page's own script (node) for a range of dates.
     *
     * @param  list<int>  $durations  rental days
     * @return list<array{days: int, total: float|int, weekly: bool, visible: string, spoken: string}>
     */
    private function productPageBreakdowns(string $html, array $durations): array
    {
        $node = (new ExecutableFinder)->find('node');

        if ($node === null) {
            $this->markTestSkipped('node is not available');
        }

        $document = new \DOMDocument;
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html);
        libxml_clear_errors();
        $card = (new \DOMXPath($document))->query('//*[@data-sticky-follow]')->item(0);

        preg_match_all('~<script>(.*?)</script>~s', $html, $scripts);
        $calendar = array_values(array_filter($scripts[1], fn (string $js): bool => str_contains($js, 'function availabilityCalendar(')));
        $this->assertCount(1, $calendar);

        $ranges = array_map(fn (int $days): array => [
            '2027-03-01',
            Carbon::parse('2027-03-01')->addDays($days - 1)->toDateString(),
        ], $durations);

        $process = new Process([$node]);
        $process->setInput(
            "globalThis.document = { body: { dataset: {} } };\n"
            .$calendar[0]
            .'const card = '.$card->getAttribute('x-data').";\n"
            .'console.log(JSON.stringify('.json_encode($ranges).'.map(([start, end]) => {'
            .' card.selectedStart = start; card.selectedEnd = end;'
            .' return { days: card.rentalDays, total: card.totalPrice, weekly: card.weeklyApplies,'
            ." visible: card.breakdownTerms.join(' '), spoken: card.spokenBreakdown }; })));\n"
        );
        $process->mustRun();

        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, array{0: string, 1: array<string, float|int|null>}>
     */
    public static function productRates(): array
    {
        $long = ['price_per_day' => 55, 'price_per_day_long' => 45, 'price_threshold_days' => 7, 'price_per_week' => 245];
        $plain = ['price_per_day' => 55, 'price_per_day_long' => null, 'price_threshold_days' => null, 'price_per_week' => 245];

        return [
            'pl, long-rental and weekly rates' => ['pl', $long],
            'en, long-rental and weekly rates' => ['en', $long],
            'pl, weekly rate' => ['pl', $plain],
            'pl, thousands' => ['pl', ['price_per_day' => 1300.5, 'price_per_week' => 6100.2] + $plain],
            'pl, long-rental rate, no weekly' => ['pl', ['price_per_week' => null] + $long],
            'pl, weekly rate not worth it' => ['pl', ['price_per_week' => 400] + $long],
        ];
    }

    /**
     * @param  array<string, float|int|null>  $rates
     */
    #[DataProvider('productRates')]
    public function test_the_product_page_prices_and_words_the_picked_dates_as_the_cart_will(string $locale, array $rates): void
    {
        app()->setLocale($locale);
        $category = RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Sprzęt', 'slug' => 'sprzet', 'is_active' => true]);
        $product = Service::factory()->itemRental()->create($rates + [
            'organization_id' => $this->org->id,
            'rental_category_id' => $category->id,
        ]);

        $html = $this->get($product->publicUrl(false))->assertOk()->getContent();
        $this->assertStringContainsString('data-weekly-breakdown', $html);

        // 1, 2 and 5 weeks; 0, 1, 2 and 5 days left over; below a week
        $durations = [1, 3, 7, 8, 9, 12, 14, 35];

        foreach ($this->productPageBreakdowns($html, $durations) as $index => $shown) {
            $days = $durations[$index];
            $pricing = app(RentalAvailabilityService::class)->calculatePricing($product->refresh(), $days, 1);
            $line = (new CartItem)->forceFill([
                'quantity' => 1,
                'rental_days' => $days,
                'unit_price' => $pricing['unit_price'],
                'total_price' => $pricing['total'],
                'price_snapshot' => $pricing,
            ]);
            $weekly = $pricing['unit'] === 'weekly';

            $this->assertSame($days, $shown['days']);
            $this->assertSame($weekly, $shown['weekly'], "{$days} days: rate");
            $this->assertEqualsWithDelta($pricing['total'], $shown['total'], 0.001, "{$days} days: total");
            // The daily case keeps the page's own "N days × rate"
            $this->assertSame($weekly ? RentalLinePrice::breakdown($line) : '', $shown['visible'], "{$days} days");
            $this->assertSame($weekly ? RentalLinePrice::spokenBreakdown($line) : '', $shown['spoken'], "{$days} days");
        }
    }

    public function test_the_product_page_uses_the_polish_plural_forms(): void
    {
        app()->setLocale('pl');
        $category = RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Sprzęt', 'slug' => 'sprzet', 'is_active' => true]);
        $product = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'rental_category_id' => $category->id,
            'price_per_day' => 55,
            'price_per_day_long' => 45,
            'price_threshold_days' => 7,
            'price_per_week' => 245,
        ]);

        $html = $this->get($product->publicUrl(false))->assertOk()->getContent();

        $this->assertSame([
            $this->nbsp('245,00~zł/tydzień × 1~tydzień + 45,00~zł/dzień × 1~dzień'),
            $this->nbsp('245,00~zł/tydzień × 1~tydzień + 45,00~zł/dzień × 2~dni'),
            $this->nbsp('245,00~zł/tydzień × 2~tygodnie + 45,00~zł/dzień × 5~dni'),
            $this->nbsp('245,00~zł/tydzień × 5~tygodni'),
        ], array_column($this->productPageBreakdowns($html, [8, 9, 19, 35]), 'visible'));
    }

    private function weeklyOrderItem(): OrderItem
    {
        $order = Order::factory()->paid()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->customer->id,
        ]);

        return OrderItem::factory()->create([
            'order_id' => $order->id,
            'service_id' => $this->service->id,
            'quantity' => 1,
            'start_date' => Carbon::today()->addDays(1),
            'end_date' => Carbon::today()->addDays(7),
            'rental_days' => 7,
            'unit_price' => 245.00,
            'total_price' => 245.00,
            'price_snapshot' => ['unit' => 'weekly', 'unit_price' => '245.00', 'total' => 245],
        ]);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function orderLocales(): array
    {
        return [
            'pl' => ['pl', '245,00~zł/tydzień', '55,00~zł/dzień'],
            'en' => ['en', '245,00~PLN/week', '55,00~PLN/day'],
        ];
    }

    #[DataProvider('orderLocales')]
    public function test_the_order_page_prints_the_unit_and_no_multiplication_after_an_extension(string $locale, string $weekly, string $daily): void
    {
        app()->setLocale($locale);
        Notification::fake();

        $item = $this->weeklyOrderItem();
        $extension = app(RentalExtensionService::class);
        $extension->approve(
            $extension->requestExtension($item, $this->customer, $item->end_date->copy()->addDays(3), null),
            User::factory()->create(),
        );
        $this->assertSame(10, $item->refresh()->rental_days);

        OrderItem::factory()->create([
            'order_id' => $item->order_id,
            'service_id' => $this->service->id,
            'unit_price' => 55.00,
            'price_snapshot' => null,
        ]);

        $html = $this->actingAs($this->customer)->get(route('orders.show', $item->order))->assertOk()->getContent();
        $text = $this->text($html);

        foreach ([$weekly, $daily] as $rate) {
            // Desktop table cell and phone card.
            $this->assertSame(2, substr_count($text, $this->nbsp($rate)), $rate);
        }
        $this->assertStringNotContainsString($this->nbsp($weekly).' ×', $text);
        $this->assertStringNotContainsString($this->nbsp('zł/szt.'), $text);
        $this->assertStringNotContainsString('PLN/pc.', $text);
    }

    public function test_the_panel_column_names_the_unit_of_each_row(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $admin->organizations()->attach($this->org->id, ['role' => 'admin']);
        session(['tenant_id' => $this->org->id]);
        $this->actingAs($admin);

        $weekly = $this->weeklyOrderItem();
        $daily = OrderItem::factory()->create([
            'order_id' => $weekly->order_id,
            'service_id' => $this->service->id,
            'unit_price' => 55.00,
            'price_snapshot' => null,
        ]);

        Livewire::test(OrderItemsRelationManager::class, ['ownerRecord' => $weekly->order, 'pageClass' => ViewOrder::class])
            ->assertTableColumnFormattedStateSet('unit_price', $this->nbsp('245,00~zł/tydzień'), record: $weekly)
            ->assertTableColumnFormattedStateSet('unit_price', $this->nbsp('55,00~zł/dzień'), record: $daily)
            ->assertSee('Cena jedn.')
            ->assertDontSee('Cena/dzień');
    }
}
