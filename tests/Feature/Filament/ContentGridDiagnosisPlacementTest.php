<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Enums\PageLayout;
use App\Filament\Resources\Pages\Pages\EditPage;
use App\Models\Organization;
use App\Models\Page;
use App\Models\RentalCategory;
use App\Models\User;
use App\Support\ContentGrid\ContentGridDiagnostics;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Cms\Concerns\BuildsGridCatalogue;
use Tests\TestCase;

/**
 * Where the diagnosis is shown in the page editor (offer phase 1, defect 1.11): the summary right under
 * "Sposób wyboru" and BEFORE the criteria; every hint about a switch under that switch; manual blocks
 * show nothing; two blocks on one page each show their own numbers; and the diagnosis is built and rendered once
 * per block however many places show a part of it.
 */
class ContentGridDiagnosisPlacementTest extends TestCase
{
    use BuildsGridCatalogue;
    use RefreshDatabase;

    private const FEATURED_HINT = 'Żaden produkt nie jest oznaczony jako Polecany — zaznacz go w Produkt → SEO i konwersja → Wyróżnienie na liście.';

    private const PROMO_HINT = 'Nie masz jeszcze promocji — utwórz ją w Promocje.';

    private const EMPTY_SHOP_HINT = 'W sklepie nie ma jeszcze widocznych produktów — dodaj je w Produkty i opublikuj.';

    private Organization $org;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-20 12:00:00');
        $this->org = Organization::factory()->equipmentRental()->create();
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->admin->organizations()->attach($this->org->id, ['role' => 'admin']);
    }

    /**
     * @param  array<string, mixed>  $blockData
     */
    private function open(array $blockData): Testable
    {
        $page = Page::create([
            'organization_id' => $this->org->id,
            'title' => 'Oferta',
            'slug' => 'oferta',
            'layout' => PageLayout::DEFAULT,
            'content' => [['type' => 'content_grid', 'data' => $blockData + ['content_type' => 'services', 'columns' => '3']]],
        ]);

        session(['tenant_id' => $this->org->id]);
        $this->actingAs($this->admin);

        return Livewire::test(EditPage::class, ['record' => $page->getKey()]);
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function html(array $query): string
    {
        return $this->open(['mode' => 'query', 'query' => $query + ['limit' => 6]])->html();
    }

    private function position(string $html, string $needle): int
    {
        $position = strpos($html, $needle);
        $this->assertNotFalse($position, "not in the editor HTML: {$needle}");

        return $position;
    }

    /**
     * What sits between two landmarks of the editor HTML.
     */
    private function between(string $html, string $from, string $to): string
    {
        $start = $this->position($html, $from);
        $end = $this->position($html, $to);
        $this->assertGreaterThan($start, $end, "'{$to}' must come after '{$from}'");

        return substr($html, $start, $end - $start);
    }

    // ---- the summary is on top ----------------------------------------------

    public function test_the_summary_sits_between_the_selection_mode_and_the_criteria(): void
    {
        $this->rental($this->org);

        $html = $this->html([]);

        $mode = $this->position($html, 'Sposób wyboru');
        $summary = $this->position($html, 'data-testid="content-grid-diagnosis"');
        $criteria = $this->position($html, 'Co pokazać');

        $this->assertGreaterThan($mode, $summary);
        $this->assertLessThan($criteria, $summary, 'the summary is not below the criteria any more');
        $this->assertLessThan($criteria, $this->position($html, 'Pasuje 1 produkt'));
        $this->assertSame(1, substr_count($html, 'data-testid="content-grid-diagnosis"'));
    }

    public function test_the_summary_and_the_criteria_share_the_sticky_wrapper(): void
    {
        $this->rental($this->org);

        $html = $this->html([]);

        $wrapper = $this->position($html, 'fi-content-grid-auto');
        $this->assertLessThan($this->position($html, 'data-testid="content-grid-diagnosis"'), $wrapper);
        $this->assertGreaterThan($this->position($html, 'Co pokazać'), $this->position($html, 'Kolejność i liczba'));
        // The wrapper is the parent of both: it opens before the summary and the criteria come after it.
        $this->assertLessThan($this->position($html, 'Co pokazać'), $wrapper);
    }

    public function test_the_headline_stays_the_only_live_region(): void
    {
        $this->rental($this->org);

        $html = $this->html(['only_featured' => true, 'only_promo' => true]);

        $this->assertSame(1, substr_count($html, 'data-testid="diagnosis-headline"'));
        $this->assertGreaterThanOrEqual(2, substr_count($html, 'data-testid="field-hints"'), 'the fixture has hints under fields');

        // The summary has the one live region (the headline); the hints under the fields have none.
        $summary = $this->between($html, 'data-testid="content-grid-diagnosis"', 'Co pokazać');
        $this->assertSame(1, substr_count($summary, 'aria-live'));
        $this->assertSame(1, substr_count($summary, 'role="status"'));

        preg_match_all('/<ul[^>]*data-testid="field-hints".*?<\/ul>/s', $html, $lists);
        $this->assertNotEmpty($lists[0]);
        foreach ($lists[0] as $list) {
            $this->assertStringNotContainsString('aria-live', $list);
            $this->assertStringNotContainsString('role="status"', $list);
        }
    }

    public function test_the_funnel_is_one_list_in_the_summary(): void
    {
        $this->rental($this->org);

        $summary = $this->between($this->html(['only_featured' => true]), 'data-testid="content-grid-diagnosis"', 'Co pokazać');

        $this->assertStringContainsString('data-testid="diagnosis-funnel"', $summary);
        $this->assertStringContainsString('Widoczne w sklepie', $summary);
    }

    // ---- hints sit at their field -------------------------------------------

    public function test_the_featured_hint_is_under_the_featured_switch_and_not_in_the_summary(): void
    {
        $this->rental($this->org, ['is_popular' => false]);

        $html = $this->html(['only_featured' => true]);

        $summary = $this->between($html, 'data-testid="content-grid-diagnosis"', 'Co pokazać');
        $this->assertStringNotContainsString(e(self::FEATURED_HINT), $summary);
        $this->assertStringNotContainsString('data-testid="diagnosis-hints"', $summary);

        $underTheSwitch = $this->between($html, 'Tylko polecane', 'Tylko produkty z ilością na stanie');
        $this->assertStringContainsString(e(self::FEATURED_HINT), $underTheSwitch);
        $this->assertStringContainsString('data-field="only_featured"', $underTheSwitch);

        // ... and only there.
        $this->assertSame(1, substr_count($html, e(self::FEATURED_HINT)));
    }

    public function test_a_hint_never_lands_under_a_neighbouring_switch(): void
    {
        $this->rental($this->org, ['is_popular' => false]);

        $html = $this->html(['only_featured' => true, 'only_promo' => true]);

        $promo = $this->between($html, 'Tylko w promocji', 'Tylko polecane');
        $this->assertStringContainsString(e(self::PROMO_HINT), $promo);
        $this->assertStringNotContainsString(e(self::FEATURED_HINT), $promo);

        $featured = $this->between($html, 'Tylko polecane', 'Tylko produkty z ilością na stanie');
        $this->assertStringContainsString(e(self::FEATURED_HINT), $featured);
        $this->assertStringNotContainsString(e(self::PROMO_HINT), $featured);
    }

    public function test_the_price_hint_is_under_the_first_price_field(): void
    {
        $this->rental($this->org);

        $html = $this->html(['price_min' => 500, 'price_max' => 100]);

        $under = $this->between($html, 'Cena od (zł)', 'Cena do (zł)');
        $this->assertStringContainsString(e('Cena „od" jest większa niż „do" — filtr ceny nie jest stosowany.'), $under);
        $this->assertSame(1, substr_count($html, 'filtr ceny nie jest stosowany'));
    }

    public function test_the_hint_about_the_link_is_under_the_link_field(): void
    {
        foreach (range(1, 8) as $i) {
            $this->rental($this->org);
        }
        $message = 'Pasuje 8 produktów, na stronie pokażemy 6 — dodaj link „Zobacz wszystkie".';

        $html = $this->html([]);

        $this->assertStringContainsString('data-field="see_all_url"', $html);
        $this->assertGreaterThan($this->position($html, 'Dokąd prowadzi link'), $this->position($html, e($message)));
        $this->assertLessThan($this->position($html, 'Podpis linku'), $this->position($html, e($message)));
        $this->assertStringNotContainsString(e($message), $this->between($html, 'data-testid="content-grid-diagnosis"', 'Co pokazać'));
    }

    public function test_the_hint_stays_in_the_description_of_its_switch(): void
    {
        $this->rental($this->org, ['is_popular' => false]);

        $html = $this->html(['only_featured' => true]);

        // The helper sentence is still the field's description (aria-describedby points at it) ...
        $this->assertMatchesRegularExpression('/aria-describedby="[^"]*only_featured-helper-text"/', $html);
        // ... and the hint is inside that very element, so it is read with the switch.
        $description = $this->between($html, 'only_featured-helper-text" class="fi-sc', 'Tylko produkty z ilością na stanie');
        $this->assertStringContainsString('Produkty z zaznaczonym', $description);
        $this->assertStringContainsString(e(self::FEATURED_HINT), $description);
    }

    public function test_a_field_without_a_hint_looks_as_before(): void
    {
        $this->rental($this->org, ['is_popular' => true]);

        $html = $this->html(['only_featured' => true]);

        $this->assertStringNotContainsString('data-testid="field-hints"', $html);
        $this->assertStringNotContainsString(e(self::FEATURED_HINT), $html);
        $this->assertStringContainsString('Produkty z zaznaczonym', $html, 'the field keeps its own helper sentence');
    }

    // ---- the summary keeps only what is about the shop -------------------------

    public function test_the_general_hint_stays_in_the_summary(): void
    {
        $html = $this->html(['only_featured' => true]);

        $summary = $this->between($html, 'data-testid="content-grid-diagnosis"', 'Co pokazać');
        $this->assertStringContainsString(e(self::EMPTY_SHOP_HINT), $summary);
        $this->assertStringContainsString('data-testid="diagnosis-hints"', $summary);
        $this->assertSame(1, substr_count($html, e(self::EMPTY_SHOP_HINT)));
    }

    public function test_a_summary_without_general_hints_has_no_hint_list(): void
    {
        $this->rental($this->org);

        $summary = $this->between($this->html([]), 'data-testid="content-grid-diagnosis"', 'Co pokazać');

        $this->assertStringNotContainsString('data-testid="diagnosis-hints"', $summary);
    }

    // ---- manual blocks -------------------------------------------------------

    public function test_a_manual_block_renders_no_diagnosis_anywhere(): void
    {
        $this->rental($this->org, ['is_popular' => false]);

        $html = $this->open(['content_items' => [], 'query' => ['only_featured' => true]])->html();

        $this->assertStringNotContainsString('data-testid="content-grid-diagnosis"', $html);
        $this->assertStringNotContainsString('data-testid="field-hints"', $html);
        $this->assertStringNotContainsString('data-testid="diagnosis-hints"', $html);
        $this->assertStringNotContainsString(e(self::FEATURED_HINT), $html);
        $this->assertStringNotContainsString('Pasuje', $html);
    }

    // ---- failure ------------------------------------------------------------

    public function test_a_failing_diagnosis_renders_nothing_and_is_logged_once(): void
    {
        Log::spy();
        $this->rental($this->org);
        session(['tenant_id' => $this->org->id]);

        $service = new ContentGridDiagnostics;
        $poisoned = true;
        DB::listen(function ($query) use (&$poisoned): void {
            // Both quote styles: SQLite quotes identifiers with ", MySQL with ` (tests.md).
            if ($poisoned && preg_match('/from [`"]services[`"]/', $query->sql) === 1) {
                throw new \RuntimeException('database went away');
            }
        });

        // Summary and every field ask in turn: all get null, and the failure is reported once.
        $this->assertNull($service->forEditor(['limit' => 6]));
        $this->assertNull($service->forEditor(['limit' => 6]));
        $this->assertNull($service->forEditor(['limit' => 6]));
        $poisoned = false;

        Log::shouldHaveReceived('warning')->once();
    }

    public function test_without_a_tenant_there_is_no_diagnosis(): void
    {
        $this->assertNull((new ContentGridDiagnostics)->forEditor(['limit' => 6]));
    }

    // ---- cost ----------------------------------------------------------------

    // ---- two blocks on one page ----------------------------------------------

    /**
     * @param  list<array<string, mixed>>  $queries  the criteria of each automatic block, in page order
     */
    private function openBlocks(array $queries): Testable
    {
        $page = Page::create([
            'organization_id' => $this->org->id,
            'title' => 'Oferta',
            'slug' => 'oferta',
            'layout' => PageLayout::DEFAULT,
            'content' => array_map(fn (array $query): array => ['type' => 'content_grid', 'data' => [
                'content_type' => 'services', 'columns' => '3', 'mode' => 'query', 'query' => $query + ['limit' => 6],
            ]], $queries),
        ]);

        session(['tenant_id' => $this->org->id]);
        $this->actingAs($this->admin);

        return Livewire::test(EditPage::class, ['record' => $page->getKey()]);
    }

    public function test_two_automatic_blocks_on_one_page_each_show_their_own_diagnosis(): void
    {
        foreach (range(1, 3) as $i) {
            $this->rental($this->org, ['is_popular' => false]);
        }

        $html = $this->openBlocks([['only_featured' => true], []])->html();

        // The sections of a Blade view are global while the page renders and keep their FIRST content: without a
        // name that is unique per diagnosis the second block would repeat the first block's numbers.
        preg_match_all('/data-testid="content-grid-diagnosis"/', $html, $found, PREG_OFFSET_CAPTURE);
        $this->assertCount(2, $found[0]);
        $secondStarts = $found[0][1][1];
        $first = substr($html, $found[0][0][1], $secondStarts - $found[0][0][1]);
        $second = substr($html, $secondStarts);

        $this->assertStringContainsString('Ten blok nie wyświetli się na stronie: żaden produkt nie spełnia kryteriów.', $first);
        $this->assertStringNotContainsString('Pasuje 3 produkty', $first);
        $this->assertStringContainsString('Pasuje 3 produkty — na stronie pokażemy 3', $second);
        $this->assertStringNotContainsString('Ten blok nie wyświetli się', $second);

        // The hint of block 1's switch is at block 1's switch, once, and block 2 (no such filter) has none.
        $this->assertSame(1, substr_count($html, e(self::FEATURED_HINT)));
        $this->assertStringContainsString(
            e(self::FEATURED_HINT),
            $this->between($first, 'Tylko polecane', 'Tylko produkty z ilością na stanie')
        );
        $this->assertStringNotContainsString('data-testid="field-hints"', $second);
    }

    // ---- a failing view ----------------------------------------------------------

    public function test_a_view_that_throws_renders_nothing_and_the_editor_still_opens(): void
    {
        Log::spy();
        $this->rental($this->org, ['is_popular' => false]);
        View::composer('filament.content-grid.diagnosis', function (): void {
            throw new \RuntimeException('view exploded');
        });

        $html = $this->html(['only_featured' => true]);

        $this->assertStringContainsString('Co pokazać', $html, 'the criteria are still there');
        $this->assertStringContainsString('Tylko polecane', $html);
        $this->assertStringNotContainsString('data-testid="content-grid-diagnosis"', $html);
        $this->assertStringNotContainsString('data-testid="field-hints"', $html);
        // The fields keep their own sentence.
        $this->assertStringContainsString('Produkty z zaznaczonym', $html);

        // Logged once, however many fields and renders asked.
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []) => $message === 'Content grid diagnostics view failed' && $context['exception'] === \RuntimeException::class)
            ->once();
    }

    // ---- every field ----------------------------------------------------------------

    /**
     * @return array<string, array{string}>
     */
    public static function criteriaFields(): array
    {
        return [
            'only_new' => ['only_new'],
            'only_promo' => ['only_promo'],
            'only_featured' => ['only_featured'],
            'only_in_stock' => ['only_in_stock'],
            'sort' => ['sort'],
            'category_ids' => ['category_ids'],
            'price_min' => ['price_min'],
            'see_all_url' => ['see_all_url'],
        ];
    }

    /**
     * The criteria that make the diagnosis speak about $field (creating the catalogue they need).
     *
     * @return array<string, mixed>
     */
    private function criteriaThatTrigger(string $field): array
    {
        switch ($field) {
            case 'only_new':
                $this->rental($this->org);

                return ['only_new' => true];                        // everything is new: the filter narrows nothing
            case 'only_promo':
                $this->rental($this->org);

                return ['only_promo' => true];                      // no promotions at all
            case 'only_featured':
                $this->rental($this->org, ['is_popular' => false]);

                return ['only_featured' => true];
            case 'only_in_stock':
                $this->rental($this->org, ['quantity_total' => 0]);

                return ['only_in_stock' => true];                   // a product with stock 0 is skipped
            case 'sort':
                $this->rental($this->org);

                return ['sort' => 'popular'];                       // no orders in the window
            case 'category_ids':
                $category = RentalCategory::factory()->create(['organization_id' => $this->org->id, 'name' => 'Wiertarki']);
                $this->rental($this->org);

                return ['category_ids' => [$category->id]];         // a category without products
            case 'price_min':
                $this->rental($this->org);

                return ['price_min' => 500, 'price_max' => 100];    // reversed range
            case 'see_all_url':
                foreach (range(1, 8) as $i) {
                    $this->rental($this->org);
                }

                return [];                                          // more than the limit, no "see all" link
        }

        $this->fail("unknown field {$field}");
    }

    private function dom(string $html): DOMXPath
    {
        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }

    #[DataProvider('criteriaFields')]
    public function test_each_hint_sits_inside_the_description_of_its_own_field(string $field): void
    {
        $html = $this->html($this->criteriaThatTrigger($field));

        $this->assertSame(1, substr_count($html, 'data-field="'.$field.'"'), "exactly one hint list for {$field}");

        if ($field === 'see_all_url') {
            // The link picker has no helper slot of Filament: the hint is in its belowContent, under the control.
            $under = $this->between($html, 'Dokąd prowadzi link', 'Podpis linku');
            $this->assertStringContainsString('data-field="see_all_url"', $under);

            return;
        }

        $xpath = $this->dom($html);
        $helper = $xpath->query("//*[contains(@id, 'query.{$field}-helper-text')]");
        $this->assertSame(1, $helper->length, "the helper element of {$field}");
        $this->assertSame(1, $xpath->query(".//ul[@data-field='{$field}']", $helper->item(0))->length, "the list of {$field} is inside its helper element");

        // The field points at that element (aria-describedby; for a Select it is inside its accessibility data).
        $this->assertGreaterThanOrEqual(2, substr_count($html, "query.{$field}-helper-text"), "{$field} is described by its helper element");
    }

    // ---- the structure the sticky CSS relies on ------------------------------------

    private function hasClass(string $class): string
    {
        return "contains(concat(' ', normalize-space(@class), ' '), ' {$class} ')";
    }

    public function test_the_markup_matches_the_chain_the_sticky_css_relies_on(): void
    {
        $this->rental($this->org);
        $xpath = $this->dom($this->html([]));
        $has = fn (string $class): string => $this->hasClass($class);

        // .fi-content-grid-auto > .fi-sc > .fi-grid-col > .fi-sc-component > .fi-content-grid-diagnosis
        $cells = $xpath->query(
            "//div[{$has('fi-content-grid-auto')}]/div[{$has('fi-sc')}]"
            ."/div[{$has('fi-grid-col')}][./div[{$has('fi-sc-component')}]/section[{$has('fi-content-grid-diagnosis')}]]"
        );
        $this->assertSame(1, $cells->length, 'the grid cell that holds the summary is where the CSS looks for it');

        // The criteria are the NEXT cell of that same `.fi-sc` - the summary has a taller parent to stick inside.
        $sc = $cells->item(0)->parentNode;
        $columns = $xpath->query("./div[{$has('fi-grid-col')}]", $sc);
        $this->assertSame(2, $columns->length);
        $this->assertTrue($columns->item(0)->isSameNode($cells->item(0)));

        $criteria = $columns->item(1)->textContent;
        foreach (['Co pokazać', 'Zawęź', 'Kolejność i liczba'] as $section) {
            $this->assertStringContainsString($section, $criteria);
            $this->assertStringNotContainsString($section, $cells->item(0)->textContent);
        }
    }

    // ---- cost -----------------------------------------------------------------------

    /**
     * @param  callable(): mixed  $open
     * @return array{views: int, builds: int} renders of the diagnosis view, and runs of the diagnosis' own catalogue aggregate
     */
    private function measure(callable $open): array
    {
        $views = 0;
        $builds = 0;
        View::creator('filament.content-grid.diagnosis', function () use (&$views): void {
            $views++;
        });
        DB::listen(function ($query) use (&$builds): void {
            if (str_contains($query->sql, ' as new_cnt')) {
                $builds++;
            }
        });
        $open();

        return ['views' => $views, 'builds' => $builds];
    }

    public function test_one_block_renders_and_builds_its_diagnosis_once_however_many_fields_show_a_part(): void
    {
        foreach (range(1, 3) as $i) {
            $this->rental($this->org);
        }

        $cost = $this->measure(fn () => $this->openBlocks([
            ['only_featured' => true, 'only_promo' => true, 'only_new' => true, 'sort' => 'popular', 'price_min' => 10, 'limit' => 2],
        ]));

        $this->assertSame(['views' => 1, 'builds' => 1], $cost);
    }

    public function test_two_blocks_cost_two_renders_and_two_builds(): void
    {
        foreach (range(1, 3) as $i) {
            $this->rental($this->org);
        }

        $cost = $this->measure(fn () => $this->openBlocks([['only_featured' => true], ['only_new' => true, 'sort' => 'popular']]));

        $this->assertSame(['views' => 2, 'builds' => 2], $cost);
    }

    public function test_a_manual_block_costs_no_render_and_no_build(): void
    {
        $this->rental($this->org);

        $cost = $this->measure(fn () => $this->open(['content_items' => []]));

        $this->assertSame(['views' => 0, 'builds' => 0], $cost);
    }
}
