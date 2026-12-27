<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Models\Organization;
use App\Models\Promotion;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Support\Cms\LinkRef;
use App\Support\Cms\LinkTargetSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Offer phase 2, step 2.7: what the one-field link picker needs from the backend - suggestions with a kind,
 * an address and a short meta line, and the description of what a field holds now.
 */
class LinkTargetSearchResultsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private LinkTargetSearch $search;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->equipmentRental()->create();
        $this->search = app(LinkTargetSearch::class);
    }

    private function category(string $name, ?Organization $org = null, bool $active = true): RentalCategory
    {
        return RentalCategory::factory()->create([
            'organization_id' => ($org ?? $this->org)->id, 'name' => $name, 'slug' => str($name)->slug()->toString(), 'is_active' => $active,
        ]);
    }

    private function product(string $name, ?int $categoryId, ?Organization $org = null, float $price = 80): Service
    {
        return Service::factory()->itemRental()->create([
            'organization_id' => ($org ?? $this->org)->id, 'rental_category_id' => $categoryId, 'name' => $name,
            'slug' => str($name)->slug()->toString(), 'price_per_day' => $price,
        ]);
    }

    public function test_results_carry_type_address_and_meta_per_suggestion(): void
    {
        $category = $this->category('Nagrzewnice olejowe');
        $this->product('Nagrzewnica olejowa Master B 100', $category->id);
        $this->product('Nagrzewnica Master BLP 33', $category->id, null, 60);

        $results = $this->search->results('nagrz', $this->org);

        $this->assertSame(['Kategorie', 'Produkty'], array_keys($results));
        $this->assertSame([
            'key' => "rental_category:{$category->id}",
            'type' => 'rental_category',
            'type_label' => 'Kategoria',
            'name' => 'Nagrzewnice olejowe',
            'meta' => '2 produkty',
            'path' => '/wypozyczalnia/nagrzewnice-olejowe',
        ], $results['Kategorie'][0]);
        $this->assertSame('Produkt', $results['Produkty'][0]['type_label']);
        $this->assertStringContainsString('60', (string) $results['Produkty'][0]['meta'], 'the price of the product');
        $this->assertSame('/wypozyczalnia/nagrzewnice-olejowe/nagrzewnica-master-blp-33', $results['Produkty'][0]['path']);
    }

    public function test_the_catalogue_suggestion_shows_its_address_and_nothing_hidden_or_foreign_is_suggested(): void
    {
        $other = Organization::factory()->equipmentRental()->create();
        $this->category('Nagrzewnice cudze', $other);
        $this->category('Nagrzewnice wyłączone', null, false);

        $results = $this->search->results('nagrz', $this->org);
        $this->assertArrayNotHasKey('Kategorie', $results);

        $catalogue = $this->search->results('wypo', $this->org)['Katalog'][0];
        $this->assertSame(['catalogue:rentals', 'Katalog', 'Katalog', '/wypozyczalnia'], [$catalogue['key'], $catalogue['type_label'], $catalogue['meta'], $catalogue['path']]);
    }

    public function test_the_number_of_queries_does_not_grow_with_the_number_of_suggestions(): void
    {
        $category = $this->category('Nagrzewnice');
        foreach (range(1, 2) as $n) {
            $this->product("Nagrzewnica {$n}", $category->id);
        }

        $count = function (): int {
            $this->app->forgetScopedInstances();
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(LinkTargetSearch::class)->results('nagrz', $this->org);

            return count(DB::getQueryLog());
        };

        $few = $count();
        foreach (range(3, 8) as $n) {
            $this->product("Nagrzewnica {$n}", $category->id);
        }

        $this->assertSame($few, $count());
    }

    public function test_the_services_catalogue_is_not_offered_to_a_rental_only_tenant(): void
    {
        $this->product('Wiertarka', null);

        $names = array_column($this->search->results('', $this->org)['Katalog'] ?? [], 'key');
        $this->assertSame(['catalogue:rentals'], $names, 'the services list would only repeat the rental products');

        $both = Organization::factory()->create(['booking_type' => 'both']);
        $this->product('Wiertarka', null, $both);
        $this->assertSame(['catalogue:rentals', 'catalogue:services'], array_column($this->search->results('', $both)['Katalog'], 'key'));
    }

    public function test_meta_is_a_human_line_not_a_path(): void
    {
        $category = $this->category('Nagrzewnice');
        $product = $this->product('Nagrzewnica', $category->id, null, 80);
        $promotion = Promotion::factory()->active()->create(['organization_id' => $this->org->id, 'title' => 'Wiosna', 'slug' => 'wiosna']);
        $page = \App\Models\Page::withoutGlobalScope('organization')->create([
            'organization_id' => $this->org->id, 'title' => 'O nas', 'slug' => 'o-nas', 'published_at' => now()->subDay(), 'show_in_menu' => false,
        ]);

        $meta = $this->search->metaFor([
            "page:{$page->id}" => new LinkRef('page', $page->id),
            "promotion:{$promotion->id}" => new LinkRef('promotion', $promotion->id),
            "product:{$product->id}" => new LinkRef('product', $product->id),
            "rental_category:{$category->id}" => new LinkRef('rental_category', $category->id),
            'catalogue:rentals' => LinkRef::catalogue('rentals'),
            'page:999999' => new LinkRef('page', 999999),
        ], $this->org);

        $this->assertSame(['Strona', 'Promocja', 'Katalog', '1 produkt', '80 zł / doba'], array_values($meta), 'a deleted target has none');
        $this->assertSame('80 zł / doba', $this->search->describe(null, ['type' => 'product', 'id' => $product->id], $this->org, true)['meta']);
        $this->assertSame('Własny adres', $this->search->describe('/x', null, $this->org)['meta']);
        $this->assertSame('Strona', $this->search->describe(null, ['type' => 'page', 'id' => $page->id], $this->org)['meta']);
        $this->assertNull($this->search->describe(null, ['type' => 'page', 'id' => 999999], $this->org, true)['meta']);
    }

    public function test_describe_names_what_a_field_holds_and_why_it_is_not_shown(): void
    {
        $category = $this->category('Wiertarki');
        $hidden = $this->category('Ukryte', null, false);
        $promotion = Promotion::factory()->active()->create(['organization_id' => $this->org->id, 'title' => 'Zimowa', 'slug' => 'zimowa', 'valid_until' => now()->subDay()]);
        $foreign = $this->category('Cudza', Organization::factory()->equipmentRental()->create());

        $ok = $this->search->describe('/stare', ['type' => 'rental_category', 'id' => $category->id], $this->org);
        $this->assertSame(['Kategoria', 'Wiertarki', '/wypozyczalnia/wiertarki', 'ok', null, null], array_values($ok), 'a category needs a query for its meta: only with $withMeta');
        $this->assertSame('0 produktów', $this->search->describe(null, ['type' => 'rental_category', 'id' => $category->id], $this->org, true)['meta']);

        $off = $this->search->describe(null, ['type' => 'rental_category', 'id' => $hidden->id], $this->org);
        $this->assertSame(['hidden', 'kategoria „Ukryte” jest nieaktywna'], [$off['status'], $off['warning']]);

        $ended = $this->search->describe(null, ['type' => 'promotion', 'id' => $promotion->id], $this->org);
        $this->assertStringContainsString('już się zakończyła', $ended['warning']);

        $gone = $this->search->describe('/x', ['type' => 'page', 'id' => 987654], $this->org);
        $this->assertSame(['Cel usunięty', 'missing'], [$gone['target_label'], $gone['status']]);

        $alien = $this->search->describe(null, ['type' => 'rental_category', 'id' => $foreign->id], $this->org);
        $this->assertSame(['Cel usunięty', 'missing', null], [$alien['target_label'], $alien['status'], $alien['path']], 'another tenant\'s object is never named');

        $own = $this->search->describe(' tel:+48600000000 ', null, $this->org);
        $this->assertSame(['Własny link', 'tel:+48600000000', 'ok'], [$own['target_type'], $own['target_label'], $own['status']]);

        $bad = $this->search->describe('javascript:alert(1)', null, $this->org);
        $this->assertSame(['invalid', null], [$bad['status'], $bad['path']]);
    }
}
