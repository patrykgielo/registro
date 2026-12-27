<?php

declare(strict_types=1);

namespace Tests\Feature\Rental;

use App\Models\Location;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Organization;
use App\Models\Service;
use App\Models\ServiceLocationStock;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Offer phase 4A: search, sorting, "free today" and pagination on `/wypozyczalnia/{category}`. */
class RentalCategoryPageTest extends TestCase
{
    use CategoryPageTestHelpers;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCategoryPage();
    }

    private function book(Service $service, int $quantity, ?Location $location = null): void
    {
        $order = Order::factory()->create(['organization_id' => $service->organization_id, 'status' => 'paid']);

        OrderItem::factory()->create([
            'order_id' => $order->id,
            'service_id' => $service->id,
            'location_id' => $location?->id,
            'quantity' => $quantity,
            'start_date' => today(),
            'end_date' => today(),
        ]);
    }

    private function stock(Service $service, Location $location, int $quantity): void
    {
        ServiceLocationStock::create([
            'organization_id' => $service->organization_id,
            'service_id' => $service->id,
            'location_id' => $location->id,
            'quantity' => $quantity,
            'is_active' => true,
        ]);
    }

    // ------------------------------------------------------------------ what is listed

    public function test_only_visible_rental_products_of_this_category_and_tenant_are_listed_and_counted(): void
    {
        $this->product('Mlot widoczny');
        $this->product('Mlot wylaczony', ['is_active' => false]);
        $this->product('Mlot z innej kategorii', ['rental_category_id' => $this->category('inna')->id]);

        // Rows the model guards would never write (raw updates, as an old import could leave them).
        $other = Organization::factory()->equipmentRental()->create(['slug' => 'cudzy', 'owner_id' => User::factory()]);
        $foreign = $this->product('Mlot cudzy', ['organization_id' => $other->id, 'rental_category_id' => null]);
        Service::withoutGlobalScope('organization')->whereKey($foreign->id)->toBase()->update(['rental_category_id' => $this->category->id]);

        $slot = Service::factory()->create([
            'organization_id' => $this->org->id, 'name' => 'Mlot na godziny', 'is_active' => true, 'published_at' => now()->subDay(),
        ]);
        Service::whereKey($slot->id)->toBase()->update(['rental_category_id' => $this->category->id]);

        foreach (['', 'q=mlot', 'q=mlot&available=1'] as $query) {
            $response = $this->page($query)->assertOk();

            $this->assertSame(['Mlot widoczny'], $this->names($response), "query: {$query}");
            $this->assertSame(1, $response->viewData('categoryTotal'), "query: {$query}");
            $this->assertSame(1, $response->viewData('services')->total(), "query: {$query}");
        }
    }

    public function test_a_tenant_without_rentals_still_sees_only_the_products_of_the_category(): void
    {
        $this->org->update(['booking_type' => 'time_slot']);
        $this->product('W kategorii');
        $this->product('Poza kategoria', ['rental_category_id' => $this->category('inna')->id]);

        $this->assertSame(['W kategorii'], $this->names($this->page()->assertOk()));
    }

    public function test_an_inactive_category_and_another_tenants_category_are_404(): void
    {
        $other = Organization::factory()->equipmentRental()->create(['slug' => 'cudzy', 'owner_id' => User::factory()]);

        $this->page('', $this->category('wylaczona', ['is_active' => false]))->assertNotFound();
        $this->page('', $this->category('cudza', org: $other))->assertNotFound();
    }

    public function test_every_product_has_the_category_relation_set_and_the_sidebar_lists_only_own_active_categories(): void
    {
        $this->product('Mlot');
        $this->category('wylaczona', ['is_active' => false]);
        $other = Organization::factory()->equipmentRental()->create(['slug' => 'cudzy', 'owner_id' => User::factory()]);
        $this->category('cudza', org: $other);

        $response = $this->page()->assertOk();

        $this->assertTrue($response->viewData('services')->items()[0]->relationLoaded('category'));
        $this->assertSame(['narzedzia'], $response->viewData('allCategories')->pluck('slug')->all());
        $this->assertArrayNotHasKey('body', $response->viewData('allCategories')->first()->getAttributes());
    }

    // ------------------------------------------------------------------ search

    public function test_every_word_must_be_in_the_name_in_any_order(): void
    {
        $this->product('Udarowy wielki mlot');
        $this->product('Mlot zwykly');
        $this->product('Wiertarka udarowa');

        $this->assertSame(['Udarowy wielki mlot'], $this->names($this->page('q=mlot+udarowy')->assertOk()));
        $this->assertSame([], $this->names($this->page('q=mlot+wiertarka')->assertOk()));
    }

    public function test_like_wildcards_and_the_escape_character_are_taken_literally(): void
    {
        foreach (['Pila 100% ostra', 'Pila 1000 zebow', 'Katownik a_b', 'Katownik axb', 'Klucz !bang', 'Klucz zwykly', 'Waz c\\d'] as $name) {
            $this->product($name);
        }

        $this->assertSame(['Pila 100% ostra'], $this->names($this->page('q='.urlencode('100%'))->assertOk()));
        $this->assertSame(['Katownik a_b'], $this->names($this->page('q='.urlencode('a_b'))->assertOk()));
        $this->assertSame(['Klucz !bang'], $this->names($this->page('q='.urlencode('!'))->assertOk()));
        $this->assertSame(['Waz c\\d'], $this->names($this->page('q='.urlencode('c\\d'))->assertOk()));
    }

    public function test_the_search_text_is_trimmed_and_cut_to_80_characters(): void
    {
        $listing = $this->page('q='.urlencode('  mlot   udarowy  '))->assertOk()->viewData('listing');
        $this->assertSame('mlot udarowy', $listing->search);
        $this->assertTrue($listing->isFiltered());

        $long = str_repeat('a', 500);
        $this->assertSame(str_repeat('a', 80), $this->page('q='.$long)->assertOk()->viewData('listing')->search);

        $this->assertSame('a b', $this->page('q=a%00%C2%A0b')->assertOk()->viewData('listing')->search);

        foreach (['q=', 'q=+++', 'q[]=mlot', 'q=%ff%fe%c3'] as $query) {
            $listing = $this->page($query)->assertOk()->viewData('listing');
            $this->assertNull($listing->search, $query);
            $this->assertFalse($listing->isFiltered(), $query);
        }
    }

    // ------------------------------------------------------------------ hostile addresses

    /** @return array<string, array{string, int}> */
    public static function hostileQueries(): array
    {
        return [
            'array q' => ['q[]=a', 200],
            'nested q' => ['q[a][b][c]=d', 200],
            'invalid utf-8' => ['q=%ff%fe%c3', 200],
            'null byte' => ['q=a%00b', 200],
            'huge q' => ['q='.str_repeat('ab+', 3000), 200],
            'many wildcards' => ['q='.str_repeat('%25_', 40), 200],
            'sql in q' => ['q=%27)%3B+DROP+TABLE+services%3B--', 200],
            'array sort' => ['sort[]=price_asc', 200],
            'unknown sort' => ['sort=price_asc%3Bdrop', 200],
            'array available' => ['available[]=1', 200],
            'odd available' => ['available=yes', 200],
            'empty page' => ['page=', 200],
            'first page' => ['page=1', 200],
            'array page' => ['page[]=1', 404],
            'text page' => ['page=abc', 404],
            'zero page' => ['page=0', 404],
            'negative page' => ['page=-1', 404],
            'fractional page' => ['page=1.5', 404],
            'past the last page' => ['page=2', 404],
            'huge page' => ['page=99999999999999999999', 404],
            'huge page, filtered' => ['available=1&page=999999999', 302],
            'array beside a filtered page past the end' => ['q=mlot&sort[]=1&x[a]=b&page=7', 302],
            'everything at once' => ['q[]=1&sort[]=2&available[]=3&page[]=4', 404],
        ];
    }

    #[DataProvider('hostileQueries')]
    public function test_no_address_value_causes_an_error(string $query, int $status): void
    {
        $this->product('Mlot');

        $this->page($query)->assertStatus($status);
    }

    public function test_an_unknown_sort_or_available_value_falls_back_to_the_default(): void
    {
        $listing = $this->page('sort=zzz&available=yes')->assertOk()->viewData('listing');

        $this->assertSame('manual', $listing->sort);
        $this->assertFalse($listing->onlyAvailable);
    }

    // ------------------------------------------------------------------ sorting

    public function test_every_sort_orders_the_list_and_products_without_a_price_come_last(): void
    {
        $price = fn (int|float|null $daily, int $order, array $extra = []) => $extra + [
            'price_per_day' => $daily, 'price' => $daily ?? 0, 'sort_order' => $order,
        ];

        $mid = $this->product('Sredni', $price(100, 2, ['created_at' => now()->subDays(3)]));
        $this->product('Tani', $price(50, 4, ['created_at' => now()->subDays(5)]));
        $this->product('Drogi', $price(300, 1, ['created_at' => now()->subDays(4)]));
        $this->product('Zero', $price(0, 3, ['created_at' => now()->subDay()]));
        $this->product('Brak ceny', $price(null, 5, ['created_at' => now()->subDays(2)]));
        $this->product('Na zapytanie', $price(10, 0, ['price_on_request' => true, 'created_at' => now()->subDays(6)]));
        $this->book($mid, 1);

        $noPrice = ['Brak ceny', 'Na zapytanie', 'Zero'];

        foreach (['price_asc' => ['Tani', 'Sredni', 'Drogi'], 'price_desc' => ['Drogi', 'Sredni', 'Tani']] as $sort => $priced) {
            $names = $this->names($this->page("sort={$sort}")->assertOk());

            $this->assertSame($priced, array_slice($names, 0, 3), $sort);
            $this->assertEqualsCanonicalizing($noPrice, array_slice($names, 3), $sort);
        }

        $this->assertSame(['Na zapytanie', 'Drogi', 'Sredni', 'Zero', 'Tani', 'Brak ceny'], $this->names($this->page()));
        $this->assertSame(['Zero', 'Brak ceny', 'Sredni', 'Drogi', 'Tani', 'Na zapytanie'], $this->names($this->page('sort=newest')));
        $this->assertSame('Sredni', $this->names($this->page('sort=popular'))[0]);
    }

    // ------------------------------------------------------------------ "free today"

    public function test_available_today_follows_todays_reservations_and_the_badge_number(): void
    {
        $this->product('Wolny', ['quantity_total' => 2]);
        $this->book($this->product('Zajety', ['quantity_total' => 1]), 1);
        $this->book($this->product('Czesciowo', ['quantity_total' => 3]), 2);
        $this->product('Pusty magazyn', ['quantity_total' => 0]);

        $all = $this->page()->assertOk();
        $badges = $all->viewData('locationAvailability');
        $expected = collect($all->viewData('services')->items())->filter(fn ($s) => $badges[$s->id] > 0)->pluck('name')->all();

        $filtered = $this->page('available=1')->assertOk();

        $this->assertEqualsCanonicalizing(['Wolny', 'Czesciowo'], $this->names($filtered));
        $this->assertSame($expected, $this->names($filtered), 'same products, same order as the badges say');
        $this->assertSame(2, $filtered->viewData('services')->total());
        $this->assertSame(4, $filtered->viewData('categoryTotal'));
        $this->assertSame(
            array_values(array_filter($badges)),
            array_values($filtered->viewData('locationAvailability'))
        );
    }

    public function test_available_today_counts_the_selected_branch_and_all_branches_without_a_choice(): void
    {
        $north = Location::factory()->for($this->org, 'organization')->create(['is_active' => true]);
        $south = Location::factory()->for($this->org, 'organization')->create(['is_active' => true]);

        $onlySouth = $this->product('Tylko poludnie', ['quantity_total' => 1]);
        $this->stock($onlySouth, $north, 0);
        $this->stock($onlySouth, $south, 1);

        $busyNorth = $this->product('Polnoc zajeta', ['quantity_total' => 2]);
        $this->stock($busyNorth, $north, 1);
        $this->stock($busyNorth, $south, 1);
        $this->book($busyNorth, 1, $north);

        $this->assertEqualsCanonicalizing(['Tylko poludnie', 'Polnoc zajeta'], $this->names($this->page('available=1')->assertOk()));

        $atNorth = $this->withSession(['selected_location_id' => $north->id])->page('available=1')->assertOk();
        $this->assertSame([], $this->names($atNorth));

        $atSouth = $this->withSession(['selected_location_id' => $south->id])->page('available=1')->assertOk();
        $this->assertEqualsCanonicalizing(['Tylko poludnie', 'Polnoc zajeta'], $this->names($atSouth));
        $this->assertSame([1, 1], array_values($atSouth->viewData('locationAvailability')));
    }

    public function test_the_available_filter_pages_the_matching_products_only_and_keeps_the_order(): void
    {
        // 30 products, every fifth one has no stock: 24 match and fill exactly one page.
        foreach (range(1, 30) as $i) {
            $this->product(sprintf('P %02d', $i), ['sort_order' => $i, 'quantity_total' => $i % 5 === 0 ? 0 : 1]);
        }
        $this->product('P 31', ['sort_order' => 31]);

        $first = $this->page('available=1')->assertOk();
        $second = $this->page('available=1&page=2')->assertOk();

        $this->assertCount(24, $first->viewData('services')->items());
        $this->assertSame(25, $first->viewData('services')->total());
        $this->assertSame('P 01', $this->names($first)[0]);
        $this->assertSame(['P 31'], $this->names($second));
        $this->assertSame([$second->viewData('services')->items()[0]->id], array_keys($second->viewData('locationAvailability')));
        $this->page('available=1&page=3')->assertRedirect(self::HOST.'/wypozyczalnia/narzedzia?available=1');
    }

    // ------------------------------------------------------------------ pagination, toolbar, body

    public function test_pages_hold_24_products_keep_the_parameters_and_end_with_404(): void
    {
        $this->products(30);

        $first = $this->page('q=produkt&sort=newest')->assertOk();
        $services = $first->viewData('services');

        $this->assertCount(24, $services->items());
        $this->assertSame(30, $services->total());
        $this->assertSame(30, $first->viewData('categoryTotal'));

        parse_str((string) parse_url($services->url(2), PHP_URL_QUERY), $query);
        $this->assertEquals(['q' => 'produkt', 'sort' => 'newest', 'page' => '2'], $query);
        $this->assertStringStartsWith(self::HOST.'/wypozyczalnia/narzedzia?', $services->url(2));

        $second = $this->page('page=2')->assertOk();
        $this->assertSame(['Produkt 25', 'Produkt 26', 'Produkt 27', 'Produkt 28', 'Produkt 29', 'Produkt 30'], $this->names($second));
        $this->assertCount(6, $second->viewData('locationAvailability'), 'availability only for the current page');

        $this->page('page=3')->assertNotFound();
        $this->page('sort=newest&page=3')->assertNotFound();
        $this->page('q=nic-takiego')->assertOk();
    }

    public function test_the_toolbar_appears_from_nine_products_and_whenever_a_filter_is_active(): void
    {
        $this->products(8);

        $this->assertFalse($this->page()->viewData('showToolbar'));
        $this->assertFalse($this->page('sort=newest')->viewData('showToolbar'));
        $this->assertTrue($this->page('q=produkt')->viewData('showToolbar'));
        $this->assertTrue($this->page('available=1')->viewData('showToolbar'));

        $this->product('Dziewiaty');

        $this->assertTrue($this->page()->viewData('showToolbar'));
    }

    public function test_the_body_is_shown_only_on_the_clean_first_page(): void
    {
        $this->category->update(['body' => '<p>Jak wybrac mlot.</p>']);
        $this->products(30);

        foreach (['', 'page=1'] as $query) {
            $response = $this->page($query)->assertOk()->assertSee('Jak wybrac mlot.');
            $this->assertStringContainsString('Jak wybrac mlot.', $response->viewData('bodyHtml'), $query);
        }

        foreach (['page=2', 'q=produkt', 'available=1', 'sort=newest'] as $query) {
            $response = $this->page($query)->assertOk()->assertDontSee('Jak wybrac mlot.');
            $this->assertNull($response->viewData('bodyHtml'), $query);
        }
    }

    public function test_a_body_without_readable_text_is_not_a_section(): void
    {
        foreach ([null, '', '<p></p>', '<p>&nbsp;</p>', '<p> <br> </p>', '<script>alert(1)</script>'] as $body) {
            // Past the model, which would already turn most of these into NULL.
            DB::table('rental_categories')->where('id', $this->category->id)->update(['body' => $body]);

            $response = $this->page()->assertOk()->assertDontSee('prose-under-list', false);
            $this->assertNull($response->viewData('bodyHtml'), var_export($body, true));
        }
    }

    public function test_the_body_reaches_the_page_cleaned(): void
    {
        $this->category->update(['body' => '<p onclick="steal()">Tresc kategorii <script>alert("body-xss")</script></p>']);

        $response = $this->page()->assertOk()
            ->assertSee('Tresc kategorii')
            ->assertDontSee('body-xss', false)
            ->assertDontSee('steal()', false);

        $this->assertStringNotContainsString('onclick', $response->viewData('bodyHtml'));
    }

    public function test_the_breadcrumbs_end_with_the_category_itself(): void
    {
        $this->assertSame(
            [
                ['name' => __('common.home'), 'url' => self::HOST],
                ['name' => __('rentals.title'), 'url' => self::HOST.'/wypozyczalnia'],
                ['name' => 'Narzedzia', 'url' => self::HOST.'/wypozyczalnia/narzedzia'],
            ],
            $this->page()->assertOk()->viewData('breadcrumbs')
        );
    }

    // ------------------------------------------------------------------ a filtered page past the end

    public function test_a_filtered_page_past_the_end_redirects_to_the_first_one_with_the_other_parameters(): void
    {
        $this->products(3);

        foreach (['q=produkt&sort=newest&page=2', 'available=1&page=5', 'q=nic&utm_source=x&page=2'] as $query) {
            $response = $this->page($query);

            $response->assertStatus(302);
            $location = (string) $response->headers->get('Location');
            $this->assertStringStartsWith(self::HOST.'/wypozyczalnia/narzedzia?', $location);

            parse_str($query, $expected);
            unset($expected['page']);
            parse_str((string) parse_url($location, PHP_URL_QUERY), $actual);
            $this->assertEquals($expected, $actual, $query);

            $this->get($location)->assertOk();
        }
    }

    public function test_switching_the_branch_on_page_two_of_the_available_list_lands_on_a_page_that_exists(): void
    {
        $north = Location::factory()->for($this->org, 'organization')->create(['is_active' => true]);
        $south = Location::factory()->for($this->org, 'organization')->create(['is_active' => true]);

        foreach (range(1, 26) as $i) {
            $service = $this->product(sprintf('P %02d', $i), ['sort_order' => $i, 'quantity_total' => 1]);
            $this->stock($service, $north, 1);
            $this->stock($service, $south, $i === 1 ? 1 : 0);
        }

        $address = self::HOST.'/wypozyczalnia/narzedzia?available=1&page=2';
        $this->withSession(['selected_location_id' => $north->id])->get($address)->assertOk();

        // What the header switcher does: choose the other branch and come back to the same address.
        $this->post(self::HOST.'/lokalizacja/wybierz', ['location_id' => $south->id, 'redirect_to' => $address])
            ->assertRedirect($address);

        $this->get($address)->assertRedirect(self::HOST.'/wypozyczalnia/narzedzia?available=1');

        $first = $this->get(self::HOST.'/wypozyczalnia/narzedzia?available=1')->assertOk();
        $this->assertSame(['P 01'], $this->names($first));
    }

    public function test_the_available_filter_loads_full_rows_for_one_page_only_also_by_popularity(): void
    {
        foreach (range(1, 30) as $i) {
            $this->product(sprintf('P %02d', $i), ['sort_order' => $i, 'quantity_total' => 2]);
        }
        $ordered = Service::where('name', 'P 27')->firstOrFail();
        $this->book($ordered, 1);

        $fullRows = [];
        Service::retrieved(function (Service $service) use (&$fullRows) {
            if (array_key_exists('name', $service->getAttributes())) {
                $fullRows[] = $service->id;
            }
        });

        $first = $this->page('available=1&sort=popular')->assertOk();

        $this->assertCount(24, $fullRows);
        $this->assertSame(30, $first->viewData('services')->total());
        $this->assertSame(['P 27', 'P 01', 'P 02'], array_slice($this->names($first), 0, 3));
        $this->assertSame(
            collect($first->viewData('services')->items())->pluck('id')->sort()->values()->all(),
            collect(array_keys($first->viewData('locationAvailability')))->sort()->values()->all()
        );
        $this->assertSame(['P 24', 'P 25', 'P 26', 'P 28', 'P 29', 'P 30'], $this->names($this->page('available=1&sort=popular&page=2')));
    }

    // ------------------------------------------------------------------ what the page renders

    private function xpath(TestResponse $response): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());

        return new DOMXPath($document);
    }

    public function test_the_toolbar_form_carries_the_current_values(): void
    {
        $this->products(9);

        $page = $this->xpath($this->page('q=produkt&sort=price_desc&available=1')->assertOk());
        $form = '//form[@role="search"][.//input[@name="q"]]';

        $this->assertSame(1, $page->query($form)->length);
        $this->assertSame('get', $page->evaluate("string({$form}/@method)"));
        $this->assertSame(self::HOST.'/wypozyczalnia/narzedzia', $page->evaluate("string({$form}/@action)"));
        $this->assertSame('produkt', $page->evaluate("string({$form}//input[@name=\"q\"]/@value)"));
        $this->assertSame('price_desc', $page->evaluate("string({$form}//select[@name=\"sort\"]/option[@selected]/@value)"));
        $this->assertSame(1, $page->query("{$form}//input[@name=\"available\"][@value=\"1\"][@checked]")->length);
        $this->assertSame(1, $page->query("{$form}//button[@type=\"submit\"]")->length);

        $clean = $this->xpath($this->page()->assertOk());
        $this->assertSame('', $clean->evaluate("string({$form}//input[@name=\"q\"]/@value)"));
        $this->assertSame(0, $clean->query("{$form}//input[@name=\"available\"][@checked]")->length);
    }

    public function test_the_controls_point_at_the_auto_submit_hint_only_with_javascript(): void
    {
        $this->products(9);

        $response = $this->page()->assertOk()
            ->assertSee('x-bind:aria-describedby="\'category-auto-submit\'"', false)
            ->assertDontSee(' aria-describedby="category-auto-submit"', false);

        $this->assertSame(2, substr_count($response->getContent(), 'x-bind:aria-describedby'));
    }

    public function test_no_toolbar_is_rendered_below_nine_products(): void
    {
        $this->products(8);
        $this->page()->assertOk()->assertDontSee('id="category-search"', false);

        $this->product('Dziewiaty');
        $this->page()->assertOk()->assertSee('id="category-search"', false);
    }

    public function test_the_filtered_count_names_the_matches_and_the_whole_category(): void
    {
        $this->products(6);
        foreach (range(1, 3) as $i) {
            $this->product("Szlifierka {$i}");
        }

        $this->page('q=szlifierka')->assertOk()
            ->assertSee(trans_choice('rentals.category.count_filtered', 9, ['shown' => 3]))
            ->assertSeeText('3')
            ->assertDontSee(trans_choice('rentals.category.count_filtered', 9, ['shown' => 9]));
    }

    private function clearLinks(TestResponse $response): int
    {
        return $this->xpath($response)->query(sprintf(
            '//a[@href="%s/wypozyczalnia/%s"][normalize-space()="%s"]',
            self::HOST,
            $this->category->slug,
            __('rentals.category.clear')
        ))->length;
    }

    public function test_no_results_and_an_empty_filtered_category_offer_to_clear_the_filters(): void
    {
        $empty = $this->page('q=cokolwiek')->assertOk()->assertSee(__('rentals.category.empty_title'));
        $this->assertSame(1, $this->clearLinks($empty));
        $this->assertSame(0, $this->clearLinks($this->page()), 'nothing to clear without a filter');

        $this->products(2);

        $response = $this->page('q=nic-takiego')->assertOk()
            ->assertSee(__('rentals.category.no_results_title'))
            ->assertDontSee(__('rentals.category.empty_title'));
        $this->assertSame(1, $this->clearLinks($response));
        $this->assertSame(1, $this->clearLinks($this->page('q=produkt')->assertOk()));
    }

    public function test_pagination_links_carry_the_listing_parameters_and_nothing_else(): void
    {
        $this->products(30);

        $queries = [
            'q=produkt&sort=newest&available=1&utm_source=x&foo[]=1' => ['q' => 'produkt', 'sort' => 'newest', 'available' => '1', 'page' => '2'],
            'sort=manual&q=&available=0' => ['page' => '2'],
        ];

        foreach ($queries as $query => $expected) {
            $hrefs = [];
            foreach ($this->xpath($this->page($query)->assertOk())->query('//a[contains(@href, "page=2")]') as $link) {
                parse_str((string) parse_url($link->getAttribute('href'), PHP_URL_QUERY), $parameters);
                $hrefs[] = $parameters;
            }

            $this->assertNotEmpty($hrefs, $query);
            foreach ($hrefs as $parameters) {
                $this->assertEquals($expected, $parameters, $query);
            }
        }
    }

    // ------------------------------------------------------------------ query count

    /** @return array<string, array{string}> */
    public static function listingVariants(): array
    {
        return ['plain' => [''], 'available' => ['available=1'], 'search by popularity' => ['q=produkt&sort=popular']];
    }

    #[DataProvider('listingVariants')]
    public function test_the_query_count_does_not_grow_with_the_number_of_products(string $query): void
    {
        $many = $this->category('duzo');
        $this->products(3);
        foreach (range(1, 30) as $i) {
            $this->product("Produkt duzy {$i}", ['rental_category_id' => $many->id]);
        }

        // Warm the per-tenant caches so only the listing is compared.
        $this->page($query)->assertOk();
        $this->page($query, $many)->assertOk();

        DB::enableQueryLog();
        $this->page($query)->assertOk();
        $few = count(DB::getQueryLog());

        DB::flushQueryLog();
        $this->assertCount(24, $this->page($query, $many)->assertOk()->viewData('services')->items());
        $lots = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($few, $lots, "3 products: {$few} queries, 30 products: {$lots}");
    }
}
