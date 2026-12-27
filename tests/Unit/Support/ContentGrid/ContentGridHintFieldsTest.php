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
use Tests\Feature\Cms\Concerns\BuildsGridCatalogue;
use Tests\TestCase;

/**
 * Where each hint of the diagnosis is shown (offer phase 1, defect 1.11): every hint names the criteria field
 * it is about, or none when it is about the shop as a whole. The editor puts a hint under its field and keeps
 * only the general ones in the summary on top of the block - so a hint with the wrong `field` ends up next to
 * the wrong switch. One test per numbered group of {@see ContentGridDiagnostics::hints()}.
 */
class ContentGridHintFieldsTest extends TestCase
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
     * The field the hint with exactly this sentence belongs to (null = general); fails when it is not produced.
     *
     * @param  array<string, mixed>  $query
     */
    private function assertHintIsAbout(?string $expectedField, string $message, array $query = [], ?Organization $org = null, int $pruned = 0): void
    {
        $diagnosis = $this->diagnose($query, $org, $pruned);
        $found = array_values(array_filter($diagnosis->hints, fn (array $hint): bool => $hint['message'] === $message));

        $this->assertCount(1, $found, "hint not produced, got:\n".implode("\n", array_column($diagnosis->hints, 'message')));
        $this->assertArrayHasKey('field', $found[0]);
        $this->assertSame($expectedField, $found[0]['field'], $message);
    }

    // ---- 1, 2: about the shop, not a field -----------------------------

    public function test_group_1_no_visible_products_is_general(): void
    {
        $this->assertHintIsAbout(null, 'W sklepie nie ma jeszcze widocznych produktów — dodaj je w Produkty i opublikuj.');
    }

    public function test_group_2_matching_but_switched_off_is_general(): void
    {
        $this->rental($this->org, ['is_popular' => true]);
        $this->rental($this->org, ['is_popular' => true, 'is_active' => false]);

        // It is caused by a switch ("only featured") but says nothing about that switch: the fix is on the product.
        $this->assertHintIsAbout(
            null,
            '1 produkt pasuje do kryteriów, ale jest nieaktywny lub w wersji roboczej — nie pokaże się na stronie.',
            ['only_featured' => true]
        );
    }

    // ---- 3: only_new ----------------------------------------------------

    public function test_group_3_nothing_new_is_about_only_new(): void
    {
        $this->backdate($this->rental($this->org), createdDaysAgo: 43);

        $this->assertHintIsAbout(
            GridDiagnosis::FIELD_ONLY_NEW,
            'Żaden produkt nie został dodany w ostatnich 30 dniach (najnowszy: 07.11.2026).',
            ['only_new' => true]
        );
    }

    public function test_group_3_everything_new_is_about_only_new(): void
    {
        foreach (range(1, 3) as $i) {
            $this->rental($this->org);
        }

        $this->assertHintIsAbout(
            GridDiagnosis::FIELD_ONLY_NEW,
            'Wszystkie produkty (3) dodano w ciągu ostatnich 30 dni (np. po imporcie katalogu) — filtr „nowe" niczego nie zawęża.',
            ['only_new' => true]
        );
    }

    // ---- 4: only_promo --------------------------------------------------

    public function test_group_4_every_promotion_hint_is_about_only_promo(): void
    {
        $this->rental($this->org);

        $this->assertHintIsAbout(GridDiagnosis::FIELD_ONLY_PROMO, 'Nie masz jeszcze promocji — utwórz ją w Promocje.', ['only_promo' => true]);

        Promotion::factory()->expired()->create(['organization_id' => $this->org->id]);
        $this->assertHintIsAbout(GridDiagnosis::FIELD_ONLY_PROMO, 'Masz 1 promocję, ale żadna nie jest teraz aktywna.', ['only_promo' => true]);

        Promotion::factory()->active()->create(['organization_id' => $this->org->id]);
        $this->assertHintIsAbout(
            GridDiagnosis::FIELD_ONLY_PROMO,
            'Brak aktywnych promocji z przypisanymi produktami — przypisz produkty w Promocje → Produkty objęte promocją.',
            ['only_promo' => true]
        );
    }

    // ---- 5: only_featured -----------------------------------------------

    public function test_group_5_nothing_featured_is_about_only_featured(): void
    {
        $this->rental($this->org, ['is_popular' => false]);

        $this->assertHintIsAbout(
            GridDiagnosis::FIELD_ONLY_FEATURED,
            'Żaden produkt nie jest oznaczony jako Polecany — zaznacz go w Produkt → SEO i konwersja → Wyróżnienie na liście.',
            ['only_featured' => true]
        );
    }

    // ---- 6: sort --------------------------------------------------------

    public function test_group_6_both_popularity_hints_are_about_sort(): void
    {
        $ordered = $this->rental($this->org);

        $this->assertHintIsAbout(
            GridDiagnosis::FIELD_SORT,
            'Brak zamówień z ostatnich 90 dni — sortowanie „najczęściej zamawiane" użyje kolejności ręcznej.',
            ['sort' => 'popular']
        );

        $this->rental($this->org);
        $this->rental($this->org);
        $this->orderFor($this->org, $ordered);

        $this->assertHintIsAbout(
            GridDiagnosis::FIELD_SORT,
            'Zamówienia obejmują tylko 1 z 3 pasujących produktów; reszta w kolejności ręcznej.',
            ['sort' => 'popular']
        );
    }

    // ---- 7: category_ids ------------------------------------------------

    public function test_group_7_every_category_hint_is_about_category_ids(): void
    {
        $empty = RentalCategory::factory()->create(['organization_id' => $this->org->id, 'name' => 'Wiertarki']);
        $inactive = RentalCategory::factory()->inactive()->create(['organization_id' => $this->org->id, 'name' => 'Wygaszona']);
        $this->rental($this->org, ['rental_category_id' => $empty->id, 'is_active' => false]);
        $this->rental($this->org, ['rental_category_id' => $inactive->id]);

        $query = ['category_ids' => [$empty->id, $inactive->id]];

        $this->assertHintIsAbout(GridDiagnosis::FIELD_CATEGORY_IDS, 'Kategoria „Wiertarki" nie ma aktywnych produktów.', $query);
        $this->assertHintIsAbout(
            GridDiagnosis::FIELD_CATEGORY_IDS,
            'Kategoria „Wygaszona" jest nieaktywna — jej strona jest ukryta, produkty nadal się pokażą w tym bloku.',
            $query
        );
        $this->assertHintIsAbout(GridDiagnosis::FIELD_CATEGORY_IDS, 'Usunięto kategorię, której już nie ma.', [], null, 1);
    }

    // ---- 8: the pair of price fields shares one hint, under the first ----

    public function test_group_8_every_price_hint_is_about_price_min(): void
    {
        $this->rental($this->org, ['price_per_day' => 12]);
        $this->rental($this->org, ['price_per_day' => 480]);
        $this->rental($this->org, ['price_per_day' => 60, 'price_on_request' => true]);

        $this->assertHintIsAbout(
            GridDiagnosis::FIELD_PRICE,
            'Cena „od" jest większa niż „do" — filtr ceny nie jest stosowany.',
            ['price_min' => 500, 'price_max' => 100]
        );
        $this->assertHintIsAbout(
            GridDiagnosis::FIELD_PRICE,
            '1 produkt „cena na zapytanie" lub bez ceny pominięto przez filtr ceny.',
            ['price_max' => 600]
        );
        $this->assertHintIsAbout(
            GridDiagnosis::FIELD_PRICE,
            'Najtańszy produkt kosztuje 12 zł, najdroższy 480 zł — Twój zakres nie obejmuje żadnego.',
            ['price_min' => 600, 'price_max' => 700]
        );
    }

    // ---- 9: only_in_stock -----------------------------------------------

    public function test_group_9_both_stock_hints_are_about_only_in_stock(): void
    {
        $this->rental($this->org, ['quantity_total' => 0]);
        $this->rental($this->org, ['quantity_total' => 3]);

        $this->assertHintIsAbout(
            GridDiagnosis::FIELD_ONLY_IN_STOCK,
            '1 produkt ma stan 0 — pominięte (filtr nie uwzględnia rezerwacji na daty).',
            ['only_in_stock' => true]
        );

        $slotOrg = $this->gridOrg('time_slot');
        $this->slot($slotOrg);

        $this->assertHintIsAbout(
            GridDiagnosis::FIELD_ONLY_IN_STOCK,
            'Filtr dotyczy tylko produktów do wypożyczenia.',
            ['only_in_stock' => true],
            $slotOrg
        );
    }

    // ---- 10: see_all_url ------------------------------------------------

    public function test_group_10_more_than_the_limit_is_about_the_see_all_link(): void
    {
        foreach (range(1, 8) as $i) {
            $this->rental($this->org);
        }

        $this->assertHintIsAbout(
            GridDiagnosis::FIELD_SEE_ALL_URL,
            'Pasuje 8 produktów, na stronie pokażemy 6 — dodaj link „Zobacz wszystkie".',
            []
        );
    }

    // ---- the contract ------------------------------------------------------

    public function test_a_field_is_always_null_or_one_of_the_known_fields_and_the_split_loses_nothing(): void
    {
        $category = RentalCategory::factory()->inactive()->create(['organization_id' => $this->org->id]);
        foreach (range(1, 8) as $i) {
            $this->rental($this->org, ['rental_category_id' => $category->id, 'quantity_total' => 0, 'price_per_day' => 20]);
        }
        $this->rental($this->org, ['is_active' => false, 'is_popular' => true]);

        $diagnosis = $this->diagnose([
            'category_ids' => [$category->id],
            'price_min' => 600,
            'price_max' => 700,
            'only_new' => true,
            'only_promo' => true,
            'only_featured' => true,
            'only_in_stock' => true,
            'sort' => 'popular',
        ], pruned: 2);

        $fields = array_unique(array_column($diagnosis->hints, 'field'));
        $this->assertGreaterThanOrEqual(5, count($fields), 'the scenario is meant to trigger hints for several fields and the summary');
        foreach ($fields as $field) {
            $this->assertTrue($field === null || in_array($field, GridDiagnosis::FIELDS, true), 'unknown field '.var_export($field, true));
        }

        $split = $diagnosis->generalHints();
        foreach (GridDiagnosis::FIELDS as $field) {
            $split = [...$split, ...$diagnosis->hintsFor($field)];
        }

        $this->assertCount(count($diagnosis->hints), $split, 'every hint is shown exactly once: in the summary or under its field');
        $this->assertEqualsCanonicalizing($diagnosis->hints, $split);
    }

    public function test_hints_keep_their_order_within_a_field(): void
    {
        $first = RentalCategory::factory()->create(['organization_id' => $this->org->id, 'name' => 'Pierwsza']);
        $second = RentalCategory::factory()->create(['organization_id' => $this->org->id, 'name' => 'Druga']);
        $this->rental($this->org);

        $messages = array_column($this->diagnose(['category_ids' => [$first->id, $second->id]])->hintsFor(GridDiagnosis::FIELD_CATEGORY_IDS), 'message');

        $this->assertSame(['Kategoria „Pierwsza" nie ma aktywnych produktów.', 'Kategoria „Druga" nie ma aktywnych produktów.'], $messages);
    }
}
