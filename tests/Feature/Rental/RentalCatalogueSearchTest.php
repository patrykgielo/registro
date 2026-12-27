<?php

declare(strict_types=1);

namespace Tests\Feature\Rental;

use App\Enums\CategoryTileLayout;
use App\Models\Organization;
use App\Models\Service;
use App\Support\Settings\SettingsManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** `/wypozyczalnia` (offer phase 4B): category tiles and the search over the whole catalogue. */
class RentalCatalogueSearchTest extends TestCase
{
    use CategoryPageTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCategoryPage();
    }

    private function catalogue(string $query = ''): TestResponse
    {
        return $this->get(self::HOST.'/wypozyczalnia'.($query === '' ? '' : '?'.$query));
    }

    public function test_the_tiles_view_counts_products_and_lists_only_those_without_a_category(): void
    {
        $second = $this->category('ogrod');
        $this->product('Wiertarka');
        $this->product('Kosiarka', ['rental_category_id' => $second->id]);
        $this->product('Drabina', ['rental_category_id' => null]);
        $this->product('Schowana', ['rental_category_id' => null, 'is_active' => false]);

        $response = $this->catalogue()->assertOk();

        $this->assertNull($response->viewData('services'));
        $this->assertSame(['Drabina'], $response->viewData('otherProducts')->pluck('name')->all());
        $this->assertSame(3, $response->viewData('productTotal'));
        $this->assertSame(2, $response->viewData('categoryTotal'));
        $this->assertSame([3], array_values($response->viewData('availability')));
        $response->assertSee('Drabina')->assertSee('wypozyczalnia/produkt/drabina', false)->assertDontSee('Wiertarka');
    }

    public function test_at_most_24_products_without_a_category_are_shown(): void
    {
        $this->product('W kategorii');
        foreach (range(1, 26) as $i) {
            $this->product(sprintf('Luzem %02d', $i), ['rental_category_id' => null, 'sort_order' => $i]);
        }

        $this->assertCount(24, $this->catalogue()->viewData('otherProducts'));
    }

    public function test_the_search_covers_every_category_and_products_without_one_but_no_other_tenant(): void
    {
        $second = $this->category('ogrod');
        $other = Organization::factory()->equipmentRental()->create();
        $this->product('Pompa szlamowa');
        $this->product('Pompa ogrodowa', ['rental_category_id' => $second->id]);
        $this->product('Pompa luzem', ['rental_category_id' => null]);
        $this->product('Pompa ukryta', ['is_active' => false]);
        $this->product('Pompa cudza', ['organization_id' => $other->id, 'rental_category_id' => null]);
        $this->product('Drabina');

        $response = $this->catalogue('q=pompa')->assertOk();

        $this->assertEqualsCanonicalizing(['Pompa szlamowa', 'Pompa ogrodowa', 'Pompa luzem'], $this->names($response));
        $this->assertNull($response->viewData('otherProducts'));
        $this->assertCount(0, $response->viewData('tiles'), 'results are shown without tiles, so none are built');
        $this->assertSame(2, $response->viewData('categoryTotal'));
        $response->assertSee('wypozyczalnia/ogrod/pompa-ogrodowa', false)->assertSee(__('rentals.index.back_to_categories'));

        $empty = $this->catalogue('q=nie-ma-takiego')->assertOk();
        $this->assertCount(2, $empty->viewData('tiles'), 'the tiles stay available for an empty result');
        $this->assertSame(2, $empty->viewData('categoryTotal'));

        // Every word must match.
        $this->assertSame(['Pompa ogrodowa'], $this->names($this->catalogue('q=pompa+ogrod')));
    }

    public function test_wildcards_are_literal_and_only_eight_words_count(): void
    {
        $this->product('Mata 100% a b c d e f g');
        $this->product('Mata 1000');

        $this->assertSame(['Mata 100% a b c d e f g'], $this->names($this->catalogue('q=100%25')));
        $this->assertSame([], $this->names($this->catalogue('q=Ma_a')));
        // The ninth word is ignored: it matches nothing and the product is still found.
        $this->assertSame(['Mata 100% a b c d e f g'], $this->names($this->catalogue('q=Mata+a+b+c+d+e+f+g+zzzz')));
        $this->assertSame([], $this->names($this->catalogue('q=zzzz+Mata')));
    }

    public function test_free_today_filters_the_whole_catalogue(): void
    {
        $this->product('Wolna');
        $this->product('Zajęta', ['rental_category_id' => null, 'quantity_total' => 0]);

        $response = $this->catalogue('available=1')->assertOk();

        $this->assertSame(['Wolna'], $this->names($response));
        $this->assertSame([3], array_values($response->viewData('availability')));
        $this->assertSame(2, $response->viewData('productTotal'));
    }

    public function test_results_are_paged_and_a_page_past_the_end_is_handled_like_on_a_category_page(): void
    {
        $this->products(25, 'Stempel');

        $this->assertCount(24, $this->names($this->catalogue('q=stempel')));
        $this->assertSame(['Stempel 25'], $this->names($this->catalogue('q=stempel&page=2')));
        $this->catalogue('q=stempel&page=3')->assertRedirect(self::HOST.'/wypozyczalnia?q=stempel');
        // The tiles view has one page.
        $this->catalogue('page=2')->assertNotFound();
        $this->catalogue('page=1')->assertOk();
    }

    public function test_a_tenant_without_categories_gets_the_product_list_with_pages(): void
    {
        $this->category->delete();
        foreach (range(1, 25) as $i) {
            $this->product(sprintf('Stempel %02d', $i), ['rental_category_id' => null, 'sort_order' => $i]);
        }

        $first = $this->catalogue()->assertOk();
        $this->assertCount(24, $this->names($first));
        $this->assertNull($first->viewData('otherProducts'));
        $this->assertSame(0, $first->viewData('categoryTotal'));
        $first->assertSee('<link rel="canonical" href="'.self::HOST.'/wypozyczalnia">', false);

        $second = $this->catalogue('page=2')->assertOk();
        $this->assertSame(['Stempel 25'], $this->names($second));
        $second->assertSee('<link rel="canonical" href="'.self::HOST.'/wypozyczalnia?page=2">', false)
            ->assertDontSee('noindex', false);
        $this->assertStringContainsString('strona 2', $second->viewData('metaTitle'));

        $this->catalogue('page=3')->assertNotFound();
    }

    public function test_canonical_robots_title_and_breadcrumbs(): void
    {
        $this->product('Wiertarka');

        $clean = $this->catalogue()->assertOk();
        $clean->assertSee('<link rel="canonical" href="'.self::HOST.'/wypozyczalnia">', false)->assertDontSee('noindex', false);
        $clean->assertSee('<title>Wypożyczalnia — '.app(SettingsManager::class)->brandName(), false);
        $clean->assertSee('"BreadcrumbList"', false);
        $this->assertNotEmpty($clean->viewData('metaDescription'));

        $searched = $this->catalogue('q=wiertarka&sort=newest');
        $searched->assertSee('<meta name="robots" content="noindex, follow">', false)
            ->assertSee('<link rel="canonical" href="'.self::HOST.'/wypozyczalnia">', false);
        $this->assertNull($searched->viewData('schemaBreadcrumbs'));

        $this->catalogue('sort=newest')->assertDontSee('noindex', false)
            ->assertSee('<link rel="canonical" href="'.self::HOST.'/wypozyczalnia">', false);
    }

    public function test_an_empty_catalogue_is_not_indexed(): void
    {
        $this->catalogue()->assertOk()->assertSee('noindex, follow', false);
    }

    #[DataProvider('badAddresses')]
    public function test_a_bad_address_never_breaks_the_page(string $query, int $status): void
    {
        $this->product('Wiertarka');

        $this->catalogue($query)->assertStatus($status);
    }

    /** @return array<string, array{string, int}> */
    public static function badAddresses(): array
    {
        return [
            'q as array' => ['q[]=a', 200],
            'sort as array' => ['sort[]=a', 200],
            'unknown sort' => ['sort=nope', 200],
            'available garbage' => ['available=yes', 200],
            'invalid utf-8' => ['q=%FF%FE', 200],
            'very long q' => ['q='.str_repeat('a+', 500), 200],
            'page zero' => ['page=0', 404],
            'page text' => ['page=abc', 404],
            'page as array' => ['page[]=1', 404],
            'huge page' => ['q=a&page=999999999999', 404],
            'all as array' => ['all[]=1', 200],
            'all garbage' => ['all=x', 200],
        ];
    }

    public function test_the_site_setting_picks_the_tile_layout(): void
    {
        $this->product('Wiertarka', ['featured_image' => 'services/featured/a.jpg']);

        $this->assertSame(CategoryTileLayout::Photo, $this->catalogue()->viewData('tileLayout'));

        DB::table('settings')->insert([
            'organization_id' => $this->org->id, 'group' => 'appearance', 'key' => 'category_tile_layout',
            'value' => json_encode(['icon']), 'created_at' => now(), 'updated_at' => now(),
        ]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->app->forgetInstance(SettingsManager::class);

        $response = $this->catalogue()->assertOk();
        $this->assertSame(CategoryTileLayout::Icon, $response->viewData('tileLayout'));
        $this->assertNull($response->viewData('tiles')->first()->photoUrl);
    }

    public function test_search_results_need_no_category_query_per_tile(): void
    {
        $queries = function (): int {
            $this->catalogue('q=sprzet')->assertOk(); // warm-up: tenant lookup, settings
            $this->app->forgetScopedInstances();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->catalogue('q=sprzet')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $add = function (int $i): void {
            $this->product("sprzet {$i}", ['rental_category_id' => $this->category("k{$i}")->id]);
        };

        $add(1);
        $add(2);
        $few = $queries();
        foreach (range(3, 8) as $i) {
            $add($i);
        }

        $this->assertSame($few, $queries());
    }

    /** A published, active time-slot service that someone filed under a rental category (or under none). */
    private function timeSlotService(string $name, ?int $categoryId): void
    {
        $service = Service::factory()->create(['organization_id' => $this->org->id, 'name' => $name]);
        DB::table('services')->where('id', $service->id)->update([
            'rental_category_id' => $categoryId,
            'is_active' => true,
            'published_at' => now()->subDay(),
        ]);
    }

    public function test_a_time_slot_service_is_neither_listed_nor_counted(): void
    {
        $this->product('Wiertarka');
        $this->timeSlotService('Mycie w kategorii', $this->category->id);
        $this->timeSlotService('Mycie luzem', null);

        $tiles = $this->catalogue()->assertOk()->assertDontSee('Mycie');
        $this->assertSame(1, $tiles->viewData('productTotal'));
        $this->assertCount(0, $tiles->viewData('otherProducts'));

        foreach (['all=1', 'available=1'] as $query) {
            $list = $this->catalogue($query);
            $this->assertSame(['Wiertarka'], $this->names($list), $query);
            $this->assertSame(1, $list->viewData('productTotal'), $query);
        }

        $this->assertSame([], $this->names($this->catalogue('q=Mycie')));
    }

    public function test_a_product_of_a_switched_off_category_has_a_working_page(): void
    {
        $off = $this->category('wylaczona', ['is_active' => false]);
        $product = $this->product('Rusztowanie', ['rental_category_id' => $off->id]);

        $this->get(self::HOST.$product->fresh()->publicUrl(false))->assertOk()->assertSee('Rusztowanie');

        // A control: an address that does not exist is a 404 on the same host.
        $this->get(self::HOST.'/wypozyczalnia/wylaczona/nie-ma-takiego')->assertNotFound();
    }

    public function test_every_counted_product_is_reachable_through_the_full_list(): void
    {
        $this->product('W kategorii', ['sort_order' => 1]);
        $off = $this->category('wylaczona', ['is_active' => false]);
        $this->product('Z wyłączonej', ['rental_category_id' => $off->id, 'sort_order' => 2]);
        foreach (range(1, 26) as $i) {
            $this->product(sprintf('Luzem %02d', $i), ['rental_category_id' => null, 'sort_order' => 10 + $i]);
        }

        $tiles = $this->catalogue()->assertOk();
        $total = $tiles->viewData('productTotal');
        $this->assertSame(28, $total);
        $tiles->assertSee('href="'.self::HOST.'/wypozyczalnia?all=1"', false)->assertSee('Zobacz wszystkie produkty (28)');

        $first = $this->catalogue('all=1')->assertOk();
        $second = $this->catalogue('all=1&page=2')->assertOk();
        $listed = [...$this->names($first), ...$this->names($second)];
        $this->assertCount($total, array_unique($listed));
        $this->assertContains('Z wyłączonej', $listed);
        $this->assertContains('Luzem 26', $listed);
        $this->assertCount(0, $first->viewData('tiles'));
        $first->assertSee('all=1&amp;page=2', false)
            ->assertSee('Wszystkie produkty')
            ->assertSee(__('rentals.index.back_to_categories'))
            ->assertSee('id="category-sort"', false)
            ->assertSee('name="all" value="1"', false)
            ->assertSee('name="available"', false)
            ->assertDontSee('id="catalogue-search"', false);
    }

    public function test_the_full_list_sorts_filters_and_pages_like_a_list(): void
    {
        $this->product('Tania', ['price_per_day' => 10, 'sort_order' => 2]);
        $this->product('Droga', ['price_per_day' => 90, 'sort_order' => 1]);
        $this->product('Zajęta', ['quantity_total' => 0, 'sort_order' => 3]);

        $this->assertSame(['Droga', 'Tania', 'Zajęta'], $this->names($this->catalogue('all=1')));
        $this->assertSame('Tania', $this->names($this->catalogue('all=1&sort=price_asc'))[0]);
        $this->assertSame(['Droga', 'Tania'], $this->names($this->catalogue('all=1&available=1')));
        $this->assertSame(['Tania'], $this->names($this->catalogue('all=1&q=tania')));
        $this->catalogue('all=1&q=nie-ma')->assertOk()->assertSee(__('rentals.category.no_results_title'));

        $this->catalogue('all=1&page=2')->assertNotFound();
        $this->catalogue('all=1&q=tania&page=2')->assertRedirect(self::HOST.'/wypozyczalnia?all=1&q=tania');
    }

    public function test_the_full_list_is_not_indexed_and_points_at_the_clean_address(): void
    {
        $this->products(25, 'Stempel');

        foreach (['all=1', 'all=1&page=2'] as $query) {
            $response = $this->catalogue($query)->assertOk()
                ->assertSee('<meta name="robots" content="noindex, follow">', false)
                ->assertSee('<link rel="canonical" href="'.self::HOST.'/wypozyczalnia">', false);
            $this->assertNull($response->viewData('schemaBreadcrumbs'));
        }

        // Only "1" asks for the list, and only on the catalogue page.
        $this->assertNull($this->catalogue('all=x')->viewData('services'));
        $this->page('all=1&page=2')->assertOk()
            ->assertSee('<link rel="canonical" href="'.self::HOST.'/wypozyczalnia/narzedzia?page=2">', false)
            ->assertDontSee('name="all"', false);
    }

    #[DataProvider('layouts')]
    public function test_the_tile_markup_of_each_layout(string $layout): void
    {
        DB::table('settings')->insert([
            'organization_id' => $this->org->id, 'group' => 'appearance', 'key' => 'category_tile_layout',
            'value' => json_encode([$layout]), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->product('Agregat', ['featured_image' => 'services/featured/a.jpg', 'price_on_request' => true]);

        $response = $this->catalogue()->assertOk()
            ->assertSee('product-card--category-'.$layout, false)
            ->assertSee('href="'.self::HOST.'/wypozyczalnia/narzedzia"', false)
            ->assertSee('Cena na zapytanie');

        $layout === 'icon'
            ? $response->assertDontSee('services/featured/a.jpg', false)
            : $response->assertSee('src="'.self::HOST.'/storage/services/featured/a.jpg"', false);
    }

    /** @return array<string, array{string}> */
    public static function layouts(): array
    {
        return ['photo' => ['photo'], 'overlay' => ['overlay'], 'icon' => ['icon']];
    }

    public function test_search_results_link_to_page_two_and_an_empty_result_links_to_the_categories(): void
    {
        $this->products(25, 'Stempel');

        $this->catalogue('q=stempel')->assertOk()->assertSee('href="'.self::HOST.'/wypozyczalnia?q=stempel&amp;page=2"', false);

        $this->catalogue('q=nie-ma-takiego')->assertOk()
            ->assertSee('href="'.self::HOST.'/wypozyczalnia/narzedzia"', false);
    }
}
