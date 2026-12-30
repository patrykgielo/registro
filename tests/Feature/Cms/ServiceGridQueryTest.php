<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Models\Organization;
use App\Models\Promotion;
use App\Models\RentalCategory;
use App\Support\ContentGrid\ServiceGridCriteria;
use App\Support\ContentGrid\ServiceGridQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Cms\Concerns\BuildsGridCatalogue;
use Tests\TestCase;

/**
 * The automatic "Siatka treści" block's product query (offer phase 1, step 1.3). Runs against
 * SQLite here and against MySQL 8 in the gate: the price expression, the NULL-last ordering and the
 * boundaries are exactly what differs between the engines.
 *
 * No tenant is resolved in these tests on purpose - isolation must come from the query's own
 * `organization_id`, which also guards console / queue use where the model scope does nothing.
 */
class ServiceGridQueryTest extends TestCase
{
    use BuildsGridCatalogue;
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        // Frozen: window boundaries and equal timestamps must not depend on the second a test runs in.
        $this->freezeTime();
        $this->org = $this->gridOrg();
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<int, string> product names in result order
     */
    private function names(array $query = [], ?Organization $org = null): array
    {
        return ServiceGridQuery::resolve(
            ServiceGridCriteria::fromBlockData($query),
            $org ?? $this->org
        )->pluck('name')->all();
    }

    public function test_with_no_filters_it_returns_the_visible_products_in_manual_order(): void
    {
        $b = $this->rental($this->org, ['name' => 'B', 'sort_order' => 2]);
        $a = $this->rental($this->org, ['name' => 'A', 'sort_order' => 1]);
        $this->slot($this->org, ['name' => 'C', 'sort_order' => 3]);

        $this->assertSame(['A', 'B', 'C'], $this->names(['limit' => 24]));
    }

    public function test_no_resolved_tenant_returns_nothing(): void
    {
        $this->rental($this->org);

        $this->assertCount(0, ServiceGridQuery::resolve(new ServiceGridCriteria, null));
    }

    // ---- visibility ----------------------------------------------------

    public function test_inactive_unpublished_and_foreign_products_never_appear(): void
    {
        $this->rental($this->org, ['name' => 'Widoczny']);
        $this->rental($this->org, ['name' => 'Wyłączony', 'is_active' => false]);
        $this->slot($this->org, ['name' => 'Szkic', 'published_at' => null]);
        $this->slot($this->org, ['name' => 'Zaplanowana', 'published_at' => now()->addDay()]);
        $this->slot($this->org, ['name' => 'Opublikowana']);

        $foreign = $this->gridOrg();
        $this->rental($foreign, ['name' => 'Cudzy']);

        $this->assertEqualsCanonicalizing(['Widoczny', 'Opublikowana'], $this->names(['limit' => 24]));
        $this->assertSame(['Cudzy'], $this->names(['limit' => 24], $foreign));
    }

    // ---- categories ----------------------------------------------------

    public function test_category_filter_takes_several_categories(): void
    {
        $drills = RentalCategory::factory()->create(['organization_id' => $this->org->id]);
        $saws = RentalCategory::factory()->create(['organization_id' => $this->org->id]);
        $other = RentalCategory::factory()->create(['organization_id' => $this->org->id]);
        $this->rental($this->org, ['name' => 'Wiertarka', 'rental_category_id' => $drills->id]);
        $this->rental($this->org, ['name' => 'Piła', 'rental_category_id' => $saws->id]);
        $this->rental($this->org, ['name' => 'Inne', 'rental_category_id' => $other->id]);
        $this->rental($this->org, ['name' => 'Bez kategorii']);

        $this->assertSame(['Wiertarka'], $this->names(['category_ids' => [$drills->id]]));
        $this->assertEqualsCanonicalizing(['Wiertarka', 'Piła'], $this->names(['category_ids' => [$drills->id, $saws->id]]));
    }

    public function test_another_tenants_category_id_matches_nothing_of_mine(): void
    {
        $foreign = $this->gridOrg();
        $foreignCategory = RentalCategory::factory()->create(['organization_id' => $foreign->id]);
        $this->rental($this->org, ['name' => 'Mój']);
        $this->rental($foreign, ['name' => 'Cudzy', 'rental_category_id' => $foreignCategory->id]);

        $this->assertSame([], $this->names(['category_ids' => [$foreignCategory->id]]));
    }

    // ---- price ---------------------------------------------------------

    public function test_price_bounds_are_inclusive_and_use_the_effective_price(): void
    {
        $this->rental($this->org, ['name' => 'R50', 'price_per_day' => 50]);
        $this->rental($this->org, ['name' => 'R100', 'price_per_day' => 100]);
        $this->rental($this->org, ['name' => 'R100.01', 'price_per_day' => 100.01]);
        $this->slot($this->org, ['name' => 'S-from', 'price' => 500, 'price_from' => 80]);
        $this->slot($this->org, ['name' => 'S-plain', 'price' => 90, 'price_from' => null]);

        $this->assertEqualsCanonicalizing(
            ['R50', 'R100', 'S-from', 'S-plain'],
            $this->names(['price_min' => 50, 'price_max' => 100, 'limit' => 24])
        );
        $this->assertEqualsCanonicalizing(['R100', 'R100.01'], $this->names(['price_min' => 100, 'price_max' => 101]));
        $this->assertEqualsCanonicalizing(['R100.01'], $this->names(['price_min' => 100.01]));
        $this->assertEqualsCanonicalizing(['R50'], $this->names(['price_max' => 50]));
    }

    public function test_a_service_with_a_from_price_is_judged_by_that_price_not_the_plain_one(): void
    {
        $this->slot($this->org, ['name' => 'Od 80', 'price' => 500, 'price_from' => 80]);

        $this->assertSame(['Od 80'], $this->names(['price_max' => 100]));
        $this->assertSame([], $this->names(['price_min' => 400]));
    }

    public function test_on_request_and_zero_priced_products_are_dropped_by_a_price_bound_but_kept_without_one(): void
    {
        $this->rental($this->org, ['name' => 'Z ceną', 'price_per_day' => 70]);
        $this->rental($this->org, ['name' => 'Na zapytanie', 'price_per_day' => 70, 'price_on_request' => true]);
        $this->rental($this->org, ['name' => 'Zero', 'price_per_day' => 0, 'price' => 0]);
        $this->rental($this->org, ['name' => 'Brak', 'price_per_day' => null, 'price' => 0]);

        $this->assertSame(['Z ceną'], $this->names(['price_max' => 1000, 'limit' => 24]));
        $this->assertSame(['Z ceną'], $this->names(['price_min' => 0, 'limit' => 24]), 'a bound of zero still means "has a price"');
        $this->assertCount(4, $this->names(['limit' => 24]));
    }

    public function test_a_reversed_price_range_is_ignored(): void
    {
        $this->rental($this->org, ['name' => 'A', 'price_per_day' => 10]);
        $this->rental($this->org, ['name' => 'B', 'price_per_day' => 900]);

        $this->assertCount(2, $this->names(['price_min' => 500, 'price_max' => 100]));
    }

    // ---- new -----------------------------------------------------------

    public function test_the_new_window_boundaries(): void
    {
        $inside = $this->backdate($this->rental($this->org, ['name' => 'Sprzed 29 dni']), createdDaysAgo: 29);
        $outside = $this->backdate($this->rental($this->org, ['name' => 'Sprzed 31 dni']), createdDaysAgo: 31);
        $scheduled = $this->rental($this->org, ['name' => 'Zaplanowany', 'published_at' => now()->addDays(3)]);

        $this->assertSame(['Sprzed 29 dni'], $this->names(['only_new' => true]));
        $this->assertEqualsCanonicalizing(['Sprzed 29 dni', 'Sprzed 31 dni'], $this->names(['only_new' => true, 'new_days' => 40]));
    }

    public function test_newness_prefers_the_publication_date_over_the_creation_date(): void
    {
        // A draft made two months ago and published yesterday is new; a rental has no publication date.
        $published = $this->backdate($this->slot($this->org, ['name' => 'Opublikowana wczoraj']), createdDaysAgo: 60, publishedDaysAgo: 1);
        $old = $this->backdate($this->slot($this->org, ['name' => 'Stara usługa']), createdDaysAgo: 10, publishedDaysAgo: 50);
        $fresh = $this->rental($this->org, ['name' => 'Świeży wynajem']);

        $this->assertEqualsCanonicalizing(['Opublikowana wczoraj', 'Świeży wynajem'], $this->names(['only_new' => true]));
    }

    // ---- featured / stock ---------------------------------------------

    public function test_featured_means_the_sellers_polecane_flag(): void
    {
        $this->rental($this->org, ['name' => 'Polecany', 'is_popular' => true]);
        $this->rental($this->org, ['name' => 'Zwykły', 'is_popular' => false]);

        $this->assertSame(['Polecany'], $this->names(['only_featured' => true]));
    }

    public function test_in_stock_drops_zero_stock_rentals_but_never_a_time_slot_service(): void
    {
        $this->rental($this->org, ['name' => 'Jest', 'quantity_total' => 2]);
        $this->rental($this->org, ['name' => 'Brak', 'quantity_total' => 0]);
        $this->slot($this->org, ['name' => 'Usługa']);

        $this->assertEqualsCanonicalizing(['Jest', 'Usługa'], $this->names(['only_in_stock' => true]));
    }

    // ---- promotion -----------------------------------------------------

    public function test_only_promo_requires_an_active_valid_promotion_of_this_tenant(): void
    {
        $covered = $this->rental($this->org, ['name' => 'Objęty']);
        $inactive = $this->rental($this->org, ['name' => 'Promocja wyłączona']);
        $expired = $this->rental($this->org, ['name' => 'Promocja minęła']);
        $upcoming = $this->rental($this->org, ['name' => 'Promocja będzie']);
        $this->rental($this->org, ['name' => 'Bez promocji']);

        Promotion::factory()->active()->forServices($covered)->create(['organization_id' => $this->org->id]);
        Promotion::factory()->inactive()->forServices($inactive)->create(['organization_id' => $this->org->id]);
        Promotion::factory()->expired()->forServices($expired)->create(['organization_id' => $this->org->id]);
        Promotion::factory()->upcoming()->forServices($upcoming)->create(['organization_id' => $this->org->id]);

        $this->assertSame(['Objęty'], $this->names(['only_promo' => true]));
    }

    public function test_a_product_in_two_promotions_appears_once(): void
    {
        $product = $this->rental($this->org, ['name' => 'Podwójnie']);
        Promotion::factory()->active()->forServices($product)->count(2)->create(['organization_id' => $this->org->id]);

        $this->assertSame(['Podwójnie'], $this->names(['only_promo' => true]));
    }

    public function test_a_cross_tenant_pivot_row_changes_nothing_for_either_tenant(): void
    {
        $other = $this->gridOrg();
        $mine = $this->rental($this->org, ['name' => 'Mój']);
        $theirs = $this->rental($other, ['name' => 'Ich']);

        $promoOfMine = Promotion::factory()->active()->create(['organization_id' => $this->org->id]);
        $promoOfTheirs = Promotion::factory()->active()->create(['organization_id' => $other->id]);

        // Raw SQL: nothing in the application would create these rows.
        DB::table('promotion_service')->insert([
            ['promotion_id' => $promoOfMine->id, 'service_id' => $theirs->id],   // my promotion, their product
            ['promotion_id' => $promoOfTheirs->id, 'service_id' => $mine->id],   // their promotion, my product
        ]);

        $this->assertSame([], $this->names(['only_promo' => true], $this->org), 'neither a foreign product nor a foreign promotion counts for me');
        $this->assertSame([], $this->names(['only_promo' => true], $other));
    }

    // ---- sorting -------------------------------------------------------

    public function test_newest_first_with_a_stable_tiebreak(): void
    {
        $old = $this->backdate($this->rental($this->org, ['name' => 'Stary']), createdDaysAgo: 10);
        $mid = $this->backdate($this->rental($this->org, ['name' => 'Średni']), createdDaysAgo: 5);
        $new = $this->backdate($this->rental($this->org, ['name' => 'Nowy']), createdDaysAgo: 1);
        $tieA = $this->backdate($this->rental($this->org, ['name' => 'Remis A']), createdDaysAgo: 5);

        $first = $this->names(['sort' => 'newest', 'limit' => 24]);

        $this->assertSame('Nowy', $first[0]);
        $this->assertSame('Stary', $first[3]);
        $this->assertSame($first, $this->names(['sort' => 'newest', 'limit' => 24]), 'the same input gives the same order');
        // Equal timestamps: the higher id first (deterministic, not engine-dependent).
        $this->assertSame(['Remis A', 'Średni'], array_slice($first, 1, 2));
    }

    public function test_price_sorts_put_unpriced_products_last_in_both_directions(): void
    {
        $this->rental($this->org, ['name' => 'Drogi', 'price_per_day' => 300]);
        $this->rental($this->org, ['name' => 'Tani', 'price_per_day' => 20]);
        $this->rental($this->org, ['name' => 'Bez ceny', 'price_per_day' => null, 'price' => 0]);
        $this->rental($this->org, ['name' => 'Zero', 'price_per_day' => 0, 'price' => 0]);
        $this->rental($this->org, ['name' => 'Na zapytanie', 'price_per_day' => 10, 'price_on_request' => true]);
        $this->slot($this->org, ['name' => 'Usługa', 'price' => 100, 'price_from' => 90]);

        $asc = $this->names(['sort' => 'price_asc', 'limit' => 24]);
        $desc = $this->names(['sort' => 'price_desc', 'limit' => 24]);

        $this->assertSame(['Tani', 'Usługa', 'Drogi'], array_slice($asc, 0, 3));
        $this->assertSame(['Drogi', 'Usługa', 'Tani'], array_slice($desc, 0, 3));
        $this->assertEqualsCanonicalizing(['Bez ceny', 'Zero', 'Na zapytanie'], array_slice($asc, 3));
        $this->assertEqualsCanonicalizing(['Bez ceny', 'Zero', 'Na zapytanie'], array_slice($desc, 3));
    }

    public function test_equal_prices_are_ordered_by_id(): void
    {
        $a = $this->rental($this->org, ['name' => 'Pierwszy', 'price_per_day' => 100]);
        $b = $this->rental($this->org, ['name' => 'Drugi', 'price_per_day' => 100]);
        $c = $this->rental($this->org, ['name' => 'Trzeci', 'price_per_day' => 100]);

        $this->assertSame(['Pierwszy', 'Drugi', 'Trzeci'], $this->names(['sort' => 'price_asc']));
        $this->assertSame(['Pierwszy', 'Drugi', 'Trzeci'], $this->names(['sort' => 'price_desc']));
    }

    /** A hidden price must not be readable from the position of the tile. */
    public function test_a_hidden_price_never_changes_the_order_of_price_on_request_products(): void
    {
        $this->rental($this->org, ['name' => 'Z ceną', 'price_per_day' => 150]);
        $first = $this->rental($this->org, ['name' => 'Koparka', 'sort_order' => 1, 'price_per_day' => 100, 'price_on_request' => true]);
        $second = $this->rental($this->org, ['name' => 'Ładowarka', 'sort_order' => 2, 'price_per_day' => 900, 'price_on_request' => true]);

        foreach ([[100, 900], [900, 100]] as [$firstPrice, $secondPrice]) {
            $first->update(['price_per_day' => $firstPrice]);
            $second->update(['price_per_day' => $secondPrice]);

            foreach (['price_asc', 'price_desc'] as $sort) {
                $this->assertSame(
                    ['Z ceną', 'Koparka', 'Ładowarka'],
                    $this->names(['sort' => $sort]),
                    "{$sort}, hidden prices {$firstPrice} / {$secondPrice}"
                );
            }
        }
    }

    public function test_price_sorts_order_the_no_price_group_by_the_panel_order_then_id(): void
    {
        $this->rental($this->org, ['name' => 'Tani', 'sort_order' => 90, 'price_per_day' => 20]);
        $this->rental($this->org, ['name' => 'Na zapytanie 30', 'sort_order' => 30, 'price_per_day' => 10, 'price_on_request' => true]);
        $this->rental($this->org, ['name' => 'Brak 10', 'sort_order' => 10, 'price_per_day' => null, 'price' => 0]);
        $this->rental($this->org, ['name' => 'Na zapytanie 20', 'sort_order' => 20, 'price_per_day' => 900, 'price_on_request' => true]);
        $this->slot($this->org, ['name' => 'Usługa bez ceny 20', 'sort_order' => 20, 'price' => 0, 'price_from' => null]);
        $this->rental($this->org, ['name' => 'Zero 5', 'sort_order' => 5, 'price_per_day' => 0, 'price' => 0]);
        $this->rental($this->org, ['name' => 'Drogi', 'sort_order' => 1, 'price_per_day' => 300]);

        $unpriced = ['Zero 5', 'Brak 10', 'Na zapytanie 20', 'Usługa bez ceny 20', 'Na zapytanie 30'];

        $this->assertSame(['Tani', 'Drogi', ...$unpriced], $this->names(['sort' => 'price_asc', 'limit' => 24]));
        $this->assertSame(['Drogi', 'Tani', ...$unpriced], $this->names(['sort' => 'price_desc', 'limit' => 24]));
    }

    public function test_the_panel_order_does_not_break_ties_between_equal_prices(): void
    {
        $this->rental($this->org, ['name' => 'Pierwszy', 'sort_order' => 2, 'price_per_day' => 100]);
        $this->rental($this->org, ['name' => 'Drugi', 'sort_order' => 1, 'price_per_day' => 100]);

        $this->assertSame(['Pierwszy', 'Drugi'], $this->names(['sort' => 'price_asc']));
        $this->assertSame(['Pierwszy', 'Drugi'], $this->names(['sort' => 'price_desc']));
    }

    // ---- limit and combinations ---------------------------------------

    public function test_limit_is_applied_and_capped_at_24(): void
    {
        foreach (range(1, 30) as $i) {
            $this->rental($this->org, ['sort_order' => $i]);
        }

        $this->assertCount(6, $this->names());
        $this->assertCount(10, $this->names(['limit' => 10]));
        $this->assertCount(24, $this->names(['limit' => 999]));
    }

    public function test_filters_combine(): void
    {
        $category = RentalCategory::factory()->create(['organization_id' => $this->org->id]);
        $match = $this->rental($this->org, ['name' => 'Pasuje', 'rental_category_id' => $category->id, 'price_per_day' => 60, 'is_popular' => true]);
        $this->rental($this->org, ['name' => 'Za drogi', 'rental_category_id' => $category->id, 'price_per_day' => 600, 'is_popular' => true]);
        $this->rental($this->org, ['name' => 'Nie polecany', 'rental_category_id' => $category->id, 'price_per_day' => 60]);
        $this->rental($this->org, ['name' => 'Inna kategoria', 'price_per_day' => 60, 'is_popular' => true]);
        Promotion::factory()->active()->forServices($match)->create(['organization_id' => $this->org->id]);

        $this->assertSame(['Pasuje'], $this->names([
            'category_ids' => [$category->id],
            'price_max' => 100,
            'only_featured' => true,
            'only_promo' => true,
            'only_new' => true,
            'only_in_stock' => true,
        ]));
    }

    public function test_the_manual_sort_is_the_same_whether_or_not_popularity_is_joined(): void
    {
        $b = $this->rental($this->org, ['name' => 'B', 'sort_order' => 2]);
        $a = $this->rental($this->org, ['name' => 'A', 'sort_order' => 1]);

        // popular with no orders anywhere = manual order
        $this->assertSame($this->names(['sort' => 'manual']), $this->names(['sort' => 'popular']));
    }

    public function test_a_stored_category_filter_is_ignored_for_a_tenant_without_rentals(): void
    {
        $slotOrg = $this->gridOrg('time_slot');
        $category = RentalCategory::factory()->create(['organization_id' => $slotOrg->id]);
        $this->slot($slotOrg, ['name' => 'Usługa A']);
        $this->slot($slotOrg, ['name' => 'Usługa B']);

        // The editor hides the field for this tenant, so a leftover id must not empty the block.
        $this->assertEqualsCanonicalizing(['Usługa A', 'Usługa B'], $this->names(['category_ids' => [$category->id]], $slotOrg));
    }

    public function test_category_options_are_empty_without_a_resolved_tenant_and_never_foreign(): void
    {
        RentalCategory::factory()->create(['organization_id' => $this->org->id, 'name' => 'Moja']);
        $foreign = $this->gridOrg();
        RentalCategory::factory()->create(['organization_id' => $foreign->id, 'name' => 'Cudza']);

        $this->assertSame([], app(\App\Support\ContentGrid\GridCategoryOptions::class)->all(), 'no tenant: nothing');

        $this->app->forgetScopedInstances();
        session(['tenant_id' => $this->org->id]);

        $this->assertSame(['Moja'], array_values(app(\App\Support\ContentGrid\GridCategoryOptions::class)->all()));
    }
}
