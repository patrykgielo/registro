<?php

declare(strict_types=1);

namespace Tests\Unit\Support\ContentGrid;

use App\Models\Organization;
use App\Models\Promotion;
use App\Models\RentalCategory;
use App\Support\ContentGrid\ContentGridDiagnostics;
use App\Support\ContentGrid\GridDiagnosis;
use App\Support\ContentGrid\ServiceGridCriteria;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Cms\Concerns\BuildsGridCatalogue;
use Tests\TestCase;

/**
 * The editor's read-out for an automatic block (offer phase 1, step 1.7): every hint of the
 * catalogue - when it fires, what it says, and that it stays silent when its condition does not hold.
 * Time is frozen at 2026-12-20 so the dates in the messages are fixed.
 */
class ContentGridDiagnosticsTest extends TestCase
{
    use BuildsGridCatalogue;
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-20 12:00:00');
        $this->org = $this->gridOrg('item_rental');
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function diagnose(array $query = [], ?Organization $org = null, int $pruned = 0): GridDiagnosis
    {
        return (new ContentGridDiagnostics)->for(ServiceGridCriteria::fromBlockData($query), $org ?? $this->org, $pruned);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<int, string>
     */
    private function hints(array $query = [], ?Organization $org = null, int $pruned = 0): array
    {
        return array_column($this->diagnose($query, $org, $pruned)->hints, 'message');
    }

    private function assertHint(string $expected, array $hints): void
    {
        $this->assertContains($expected, $hints, "missing hint, got:\n".implode("\n", $hints));
    }

    // ---- headline and funnel ------------------------------------------

    public function test_the_headline_counts_matching_and_shown(): void
    {
        foreach (range(1, 12) as $i) {
            $this->rental($this->org);
        }

        $diagnosis = $this->diagnose();

        $this->assertSame(12, $diagnosis->matching);
        $this->assertSame(6, $diagnosis->shown);
        $this->assertSame('Pasuje 12 produktów — na stronie pokażemy 6', $diagnosis->headline);
        $this->assertSame('info', $diagnosis->headlineLevel);
    }

    public function test_the_headline_uses_polish_plural_forms(): void
    {
        $expect = [1 => 'Pasuje 1 produkt', 2 => 'Pasuje 2 produkty', 5 => 'Pasuje 5 produktów', 12 => 'Pasuje 12 produktów', 22 => 'Pasuje 22 produkty'];
        $created = 0;
        foreach ($expect as $count => $text) {
            while ($created < $count) {
                $this->rental($this->org);
                $created++;
            }
            $this->assertStringStartsWith($text.' —', $this->diagnose(['limit' => 24])->headline, "for {$count}");
        }
    }

    public function test_zero_matches_is_a_danger_headline(): void
    {
        $this->rental($this->org, ['is_popular' => false]);

        $diagnosis = $this->diagnose(['only_featured' => true]);

        $this->assertSame(0, $diagnosis->matching);
        $this->assertSame('danger', $diagnosis->headlineLevel);
        $this->assertSame('Ten blok nie wyświetli się na stronie: żaden produkt nie spełnia kryteriów.', $diagnosis->headline);
    }

    public function test_the_funnel_marks_the_first_step_that_empties_the_list(): void
    {
        $category = RentalCategory::factory()->create(['organization_id' => $this->org->id]);
        foreach (range(1, 3) as $i) {
            $this->rental($this->org, ['rental_category_id' => $category->id]);
        }
        $this->rental($this->org);
        $this->rental($this->org);
        // Everything was added "today", so "new" keeps all of them; promotion is what empties it.

        $diagnosis = $this->diagnose(['category_ids' => [$category->id], 'only_new' => true, 'only_promo' => true]);

        $this->assertSame(
            [['visible', 5, false], ['categories', 3, false], ['new', 3, false], ['promo', 0, true]],
            array_map(fn ($s) => [$s['key'], $s['count'], $s['zeroing']], $diagnosis->funnel)
        );
        $this->assertSame('Widoczne w sklepie', $diagnosis->funnel[0]['label']);
        $this->assertSame('w wybranych kategoriach', $diagnosis->funnel[1]['label']);
    }

    public function test_only_the_first_zero_is_marked(): void
    {
        $this->rental($this->org);

        $diagnosis = $this->diagnose(['only_featured' => true, 'only_promo' => true]);

        $zeroing = array_values(array_filter($diagnosis->funnel, fn ($s) => $s['zeroing']));
        $this->assertCount(1, $zeroing);
        $this->assertSame('promo', $zeroing[0]['key'], 'promo comes before featured in the funnel');
    }

    // ---- 1, 2: nothing visible, hidden but matching ---------------------

    public function test_no_visible_products_at_all(): void
    {
        $this->assertHint(
            'W sklepie nie ma jeszcze widocznych produktów — dodaj je w Produkty i opublikuj.',
            $this->hints()
        );
    }

    public function test_no_such_hint_when_the_shop_has_products(): void
    {
        $this->rental($this->org);

        $this->assertNotContains('W sklepie nie ma jeszcze widocznych produktów — dodaj je w Produkty i opublikuj.', $this->hints());
    }

    public function test_inactive_and_draft_products_that_would_match_are_reported(): void
    {
        $this->rental($this->org, ['name' => 'Widoczny', 'is_popular' => true]);
        $this->rental($this->org, ['name' => 'Wyłączony', 'is_popular' => true, 'is_active' => false]);
        $this->slot($this->org, ['name' => 'Szkic', 'is_popular' => true, 'published_at' => null]);

        $this->assertHint(
            '2 produkty pasują do kryteriów, ale są nieaktywne lub w wersji roboczej — nie pokażą się na stronie.',
            $this->hints(['only_featured' => true])
        );
    }

    public function test_one_hidden_product_uses_the_singular(): void
    {
        $this->rental($this->org, ['is_popular' => true, 'is_active' => false]);

        $this->assertHint(
            '1 produkt pasuje do kryteriów, ale jest nieaktywny lub w wersji roboczej — nie pokaże się na stronie.',
            $this->hints(['only_featured' => true])
        );
    }

    // ---- 3: new ---------------------------------------------------------

    public function test_nothing_new_names_the_newest_date(): void
    {
        $this->backdate($this->rental($this->org), createdDaysAgo: 43);   // 2026-11-07
        $this->backdate($this->rental($this->org), createdDaysAgo: 80);

        $this->assertHint(
            'Żaden produkt nie został dodany w ostatnich 30 dniach (najnowszy: 07.11.2026).',
            $this->hints(['only_new' => true])
        );
    }

    public function test_the_window_in_the_message_follows_the_setting(): void
    {
        $this->backdate($this->rental($this->org), createdDaysAgo: 43);

        $this->assertHint(
            'Żaden produkt nie został dodany w ostatnich 7 dniach (najnowszy: 07.11.2026).',
            $this->hints(['only_new' => true, 'new_days' => 7])
        );
        $this->assertHint(
            'Żaden produkt nie został dodany w ostatnim dniu (najnowszy: 07.11.2026).',
            $this->hints(['only_new' => true, 'new_days' => 1])
        );
    }

    public function test_the_newest_date_prefers_the_publication_date(): void
    {
        $slot = $this->slot($this->org);
        $this->backdate($slot, createdDaysAgo: 200, publishedDaysAgo: 43);

        $this->assertHint('Żaden produkt nie został dodany w ostatnich 30 dniach (najnowszy: 07.11.2026).', $this->hints(['only_new' => true]));
    }

    public function test_everything_new_says_the_filter_narrows_nothing(): void
    {
        foreach (range(1, 3) as $i) {
            $this->rental($this->org);
        }

        $this->assertHint(
            'Wszystkie produkty (3) dodano w ciągu ostatnich 30 dni (np. po imporcie katalogu) — filtr „nowe" niczego nie zawęża.',
            $this->hints(['only_new' => true])
        );
    }

    public function test_a_filter_that_really_narrows_gets_no_new_hint(): void
    {
        $this->rental($this->org);
        $this->backdate($this->rental($this->org), createdDaysAgo: 90);

        $hints = $this->hints(['only_new' => true]);

        $this->assertSame([], array_values(array_filter($hints, fn ($h) => str_contains($h, 'dodan'))));
    }

    public function test_no_new_hint_when_the_filter_is_off(): void
    {
        $this->backdate($this->rental($this->org), createdDaysAgo: 90);

        $this->assertSame([], array_values(array_filter($this->hints(), fn ($h) => str_contains($h, 'dodan'))));
    }

    // ---- 4: promotion ---------------------------------------------------

    public function test_no_promotions_at_all(): void
    {
        $this->rental($this->org);

        $this->assertHint('Nie masz jeszcze promocji — utwórz ją w Promocje.', $this->hints(['only_promo' => true]));
    }

    public function test_promotions_exist_but_none_is_active_now(): void
    {
        $this->rental($this->org);
        Promotion::factory()->inactive()->create(['organization_id' => $this->org->id]);
        Promotion::factory()->create([
            'organization_id' => $this->org->id,
            'valid_from' => '2027-01-05 00:00:00',
            'valid_until' => '2027-02-05 00:00:00',
        ]);

        $this->assertHint(
            'Masz 2 promocje, ale żadna nie jest teraz aktywna; najbliższa zaczyna się 05.01.2027.',
            $this->hints(['only_promo' => true])
        );
    }

    public function test_inactive_promotions_without_a_future_start_have_no_date(): void
    {
        $this->rental($this->org);
        Promotion::factory()->expired()->create(['organization_id' => $this->org->id]);

        $this->assertHint('Masz 1 promocję, ale żadna nie jest teraz aktywna.', $this->hints(['only_promo' => true]));
    }

    public function test_active_promotions_without_products(): void
    {
        $this->rental($this->org);
        Promotion::factory()->active()->create(['organization_id' => $this->org->id]);

        $this->assertHint(
            'Brak aktywnych promocji z przypisanymi produktami — przypisz produkty w Promocje → Produkty objęte promocją.',
            $this->hints(['only_promo' => true])
        );
    }

    public function test_an_active_promotion_with_products_raises_no_promotion_hint(): void
    {
        $product = $this->rental($this->org);
        Promotion::factory()->active()->forServices($product)->create(['organization_id' => $this->org->id]);

        $hints = $this->hints(['only_promo' => true]);

        $this->assertSame([], array_values(array_filter($hints, fn ($h) => str_contains($h, 'promocj'))));
    }

    public function test_the_promotion_hints_stay_off_when_the_filter_is_off(): void
    {
        $this->rental($this->org);

        $this->assertSame([], array_values(array_filter($this->hints(), fn ($h) => str_contains($h, 'promocj'))));
    }

    // ---- 5: featured ----------------------------------------------------

    public function test_nothing_is_marked_polecane(): void
    {
        $this->rental($this->org, ['is_popular' => false]);

        $this->assertHint(
            'Żaden produkt nie jest oznaczony jako Polecany — zaznacz go w Produkt → SEO i konwersja → Wyróżnienie na liście.',
            $this->hints(['only_featured' => true])
        );
    }

    public function test_no_featured_hint_when_something_is_marked(): void
    {
        $this->rental($this->org, ['is_popular' => true]);

        $this->assertSame([], array_values(array_filter($this->hints(['only_featured' => true]), fn ($h) => str_contains($h, 'Polecany'))));
    }

    // ---- 6: popularity --------------------------------------------------

    public function test_no_orders_in_the_window(): void
    {
        $this->rental($this->org);

        $this->assertHint(
            'Brak zamówień z ostatnich 90 dni — sortowanie „najczęściej zamawiane" użyje kolejności ręcznej.',
            $this->hints(['sort' => 'popular'])
        );
    }

    public function test_orders_cover_only_part_of_the_matching_products(): void
    {
        $ordered = $this->rental($this->org);
        $this->rental($this->org);
        $this->rental($this->org);
        $this->orderFor($this->org, $ordered);

        $this->assertHint(
            'Zamówienia obejmują tylko 1 z 3 pasujących produktów; reszta w kolejności ręcznej.',
            $this->hints(['sort' => 'popular'])
        );
    }

    public function test_full_coverage_gives_no_popularity_hint(): void
    {
        $a = $this->rental($this->org);
        $b = $this->rental($this->org);
        $this->orderFor($this->org, $a);
        $this->orderFor($this->org, $b);

        $this->assertSame([], array_values(array_filter($this->hints(['sort' => 'popular']), fn ($h) => str_contains($h, 'zamówie') || str_contains($h, 'Zamówie'))));
    }

    public function test_the_source_is_named_after_what_the_tenant_sells(): void
    {
        $slotOrg = $this->gridOrg('time_slot');
        $this->slot($slotOrg);
        $bothOrg = $this->gridOrg('both');
        $this->rental($bothOrg);

        $this->assertHint('Brak rezerwacji z ostatnich 90 dni — sortowanie „najczęściej zamawiane" użyje kolejności ręcznej.', $this->hints(['sort' => 'popular'], $slotOrg));
        $this->assertHint('Brak zamówień i rezerwacji z ostatnich 90 dni — sortowanie „najczęściej zamawiane" użyje kolejności ręcznej.', $this->hints(['sort' => 'popular'], $bothOrg));
    }

    public function test_no_popularity_hint_for_other_sorts(): void
    {
        $this->rental($this->org);

        $this->assertSame([], array_values(array_filter($this->hints(['sort' => 'newest']), fn ($h) => str_contains($h, 'najczęściej'))));
    }

    // ---- 7: categories --------------------------------------------------

    public function test_a_category_without_visible_products(): void
    {
        $category = RentalCategory::factory()->create(['organization_id' => $this->org->id, 'name' => 'Wiertarki']);
        $this->rental($this->org, ['rental_category_id' => $category->id, 'is_active' => false]);
        $this->rental($this->org);

        $this->assertHint('Kategoria „Wiertarki" nie ma aktywnych produktów.', $this->hints(['category_ids' => [$category->id]]));
    }

    public function test_an_inactive_category_is_explained(): void
    {
        $category = RentalCategory::factory()->inactive()->create(['organization_id' => $this->org->id, 'name' => 'Wygaszona']);
        $this->rental($this->org, ['rental_category_id' => $category->id]);

        $hints = $this->hints(['category_ids' => [$category->id]]);

        $this->assertHint('Kategoria „Wygaszona" jest nieaktywna — jej strona jest ukryta, produkty nadal się pokażą w tym bloku.', $hints);
        $this->assertNotContains('Kategoria „Wygaszona" nie ma aktywnych produktów.', $hints);
    }

    public function test_a_healthy_category_has_no_hint(): void
    {
        $category = RentalCategory::factory()->create(['organization_id' => $this->org->id, 'name' => 'Zdrowa']);
        $this->rental($this->org, ['rental_category_id' => $category->id]);

        $this->assertSame([], array_values(array_filter($this->hints(['category_ids' => [$category->id]]), fn ($h) => str_contains($h, 'Kategoria'))));
    }

    public function test_pruned_categories_are_reported(): void
    {
        $this->rental($this->org);

        $this->assertHint('Usunięto kategorię, której już nie ma.', $this->hints([], null, 1));
        $this->assertHint('Usunięto 3 kategorie, których już nie ma.', $this->hints([], null, 3));
        $this->assertHint('Usunięto 5 kategorii, których już nie ma.', $this->hints([], null, 5));
    }

    // ---- 8: price -------------------------------------------------------

    public function test_unpriced_products_skipped_by_a_price_filter_are_counted(): void
    {
        $this->rental($this->org, ['price_per_day' => 50]);
        $this->rental($this->org, ['price_per_day' => 60, 'price_on_request' => true]);
        $this->rental($this->org, ['price_per_day' => 0, 'price' => 0]);

        $this->assertHint(
            '2 produkty „cena na zapytanie" lub bez ceny pominięto przez filtr ceny.',
            $this->hints(['price_max' => 100])
        );
    }

    public function test_no_unpriced_hint_without_a_price_filter(): void
    {
        $this->rental($this->org, ['price_per_day' => 0, 'price' => 0]);

        $this->assertSame([], array_values(array_filter($this->hints(), fn ($h) => str_contains($h, 'cena na zapytanie'))));
    }

    public function test_a_range_outside_the_catalogue_names_the_actual_prices(): void
    {
        $this->rental($this->org, ['price_per_day' => 12]);
        $this->rental($this->org, ['price_per_day' => 480]);
        $this->rental($this->org, ['price_per_day' => 99.5]);

        $this->assertHint(
            'Najtańszy produkt kosztuje 12 zł, najdroższy 480 zł — Twój zakres nie obejmuje żadnego.',
            $this->hints(['price_min' => 600, 'price_max' => 700])
        );
        $this->assertHint(
            'Najtańszy produkt kosztuje 12 zł, najdroższy 480 zł — Twój zakres nie obejmuje żadnego.',
            $this->hints(['price_max' => 5])
        );
    }

    public function test_prices_with_grosze_are_shown_with_a_decimal_comma(): void
    {
        $this->rental($this->org, ['price_per_day' => 12.5]);

        $this->assertHint(
            'Najtańszy produkt kosztuje 12,50 zł, najdroższy 12,50 zł — Twój zakres nie obejmuje żadnego.',
            $this->hints(['price_min' => 100])
        );
    }

    public function test_a_range_that_hits_products_gets_no_disjoint_hint(): void
    {
        $this->rental($this->org, ['price_per_day' => 50]);

        $this->assertSame([], array_values(array_filter($this->hints(['price_min' => 40, 'price_max' => 60]), fn ($h) => str_contains($h, 'Najtańszy'))));
    }

    public function test_a_reversed_range_warns_that_the_filter_is_not_applied(): void
    {
        $this->rental($this->org);

        $this->assertHint(
            'Cena „od" jest większa niż „do" — filtr ceny nie jest stosowany.',
            $this->hints(['price_min' => 500, 'price_max' => 100])
        );
    }

    // ---- 9: stock -------------------------------------------------------

    public function test_zero_stock_products_are_counted(): void
    {
        $this->rental($this->org, ['quantity_total' => 0]);
        $this->rental($this->org, ['quantity_total' => 0]);
        $this->rental($this->org, ['quantity_total' => 3]);

        $this->assertHint(
            '2 produkty mają stan 0 — pominięte (filtr nie uwzględnia rezerwacji na daty).',
            $this->hints(['only_in_stock' => true])
        );
    }

    public function test_the_stock_filter_means_nothing_for_a_tenant_without_rentals(): void
    {
        $slotOrg = $this->gridOrg('time_slot');
        $this->slot($slotOrg);

        $this->assertHint('Filtr dotyczy tylko produktów do wypożyczenia.', $this->hints(['only_in_stock' => true], $slotOrg));
    }

    // ---- 10: limit ------------------------------------------------------

    public function test_more_matches_than_the_limit_suggests_a_see_all_link(): void
    {
        foreach (range(1, 37) as $i) {
            $this->rental($this->org);
        }

        $this->assertHint('Pasuje 37 produktów, na stronie pokażemy 6 — dodaj link „Zobacz wszystkie".', $this->hints());
        $this->assertSame([], array_values(array_filter($this->hints(['see_all_url' => '/wypozyczalnia']), fn ($h) => str_contains($h, 'Zobacz wszystkie'))));
    }

    public function test_no_limit_hint_when_everything_fits(): void
    {
        $this->rental($this->org);

        $this->assertSame([], array_values(array_filter($this->hints(), fn ($h) => str_contains($h, 'Zobacz wszystkie'))));
    }

    // ---- isolation and cost ----------------------------------------------

    public function test_another_tenants_data_changes_no_number_and_no_date(): void
    {
        $this->backdate($this->rental($this->org, ['price_per_day' => 100]), createdDaysAgo: 43);
        $before = $this->diagnose(['only_new' => true, 'price_min' => 10, 'sort' => 'popular']);
        $beforeHints = array_column($before->hints, 'message');

        $other = $this->gridOrg('item_rental');
        $stranger = $this->rental($other, ['price_per_day' => 5, 'is_popular' => true]);
        $this->orderFor($other, $stranger);
        Promotion::factory()->active()->forServices($stranger)->create(['organization_id' => $other->id]);
        RentalCategory::factory()->create(['organization_id' => $other->id]);

        $after = $this->diagnose(['only_new' => true, 'price_min' => 10, 'sort' => 'popular']);

        $this->assertSame($before->matching, $after->matching);
        $this->assertSame($before->funnel, $after->funnel);
        $this->assertSame($beforeHints, array_column($after->hints, 'message'));
        $this->assertStringContainsString('07.11.2026', implode(' ', $beforeHints), 'the newest date is mine, not the stranger\'s fresh product');

        $promoOnly = array_column($this->diagnose(['only_promo' => true])->hints, 'message');
        $this->assertContains('Nie masz jeszcze promocji — utwórz ją w Promocje.', $promoOnly, 'the stranger\'s promotion is not mine');
    }

    public function test_a_full_criteria_set_costs_at_most_twelve_queries(): void
    {
        $category = RentalCategory::factory()->create(['organization_id' => $this->org->id]);
        $product = $this->rental($this->org, ['rental_category_id' => $category->id, 'is_popular' => true]);
        Promotion::factory()->active()->forServices($product)->create(['organization_id' => $this->org->id]);
        $this->orderFor($this->org, $product);

        $criteria = ServiceGridCriteria::fromBlockData([
            'category_ids' => [$category->id],
            'price_min' => 10,
            'price_max' => 500,
            'only_new' => true,
            'only_promo' => true,
            'only_featured' => true,
            'only_in_stock' => true,
            'sort' => 'popular',
        ]);

        DB::enableQueryLog();
        (new ContentGridDiagnostics)->for($criteria, $this->org, 2);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(12, $queries, "{$queries} queries");
    }

    public function test_the_result_is_memoised_per_instance(): void
    {
        $this->rental($this->org);
        $diagnostics = new ContentGridDiagnostics;
        $criteria = ServiceGridCriteria::fromBlockData(['only_new' => true]);

        DB::enableQueryLog();
        $first = $diagnostics->for($criteria, $this->org);
        $afterFirst = count(DB::getQueryLog());
        $second = $diagnostics->for($criteria, $this->org);
        $afterSecond = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($first, $second);
        $this->assertSame($afterFirst, $afterSecond, 'the second call must not touch the database');
    }

    public function test_category_filter_and_hints_are_ignored_for_a_tenant_without_rentals(): void
    {
        $slotOrg = $this->gridOrg('time_slot');
        $category = RentalCategory::factory()->create(['organization_id' => $slotOrg->id, 'name' => 'Ukryta']);
        $this->slot($slotOrg);

        $diagnosis = $this->diagnose(['category_ids' => [$category->id]], $slotOrg, 2);

        $this->assertSame(1, $diagnosis->matching);
        $this->assertSame(['visible'], array_column($diagnosis->funnel, 'key'));
        $this->assertSame([], array_values(array_filter(array_column($diagnosis->hints, 'message'), fn ($h) => str_contains($h, 'ategori'))));
    }

    public function test_a_stray_cross_tenant_pivot_row_does_not_count_as_a_promotion_with_products(): void
    {
        $this->rental($this->org);
        $other = $this->gridOrg('item_rental');
        $theirs = $this->rental($other);
        $promotion = Promotion::factory()->active()->create(['organization_id' => $this->org->id]);

        // My promotion linked (raw SQL) to another tenant's product only.
        DB::table('promotion_service')->insert(['promotion_id' => $promotion->id, 'service_id' => $theirs->id]);

        $this->assertHint(
            'Brak aktywnych promocji z przypisanymi produktami — przypisz produkty w Promocje → Produkty objęte promocją.',
            $this->hints(['only_promo' => true])
        );
    }
}
