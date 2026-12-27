<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The core guarantee of the per-tab save: saving one tab writes exactly the columns that tab owns, every column / JSON
 * key owned by another tab stays byte-identical in the DB, and the unsaved edits of the other tabs stay in the form.
 * Plus the tab map (`getTabSaveMap()`) that says which tab owns which path.
 *
 * Fixtures: `ServiceFormPerTabSaveTestCase`.
 */
class ServiceFormPerTabSaveOwnershipTest extends ServiceFormPerTabSaveTestCase
{
    /** `featured_image_is_cutout` is derived from `featured_image` by the model. */
    private const PODSTAWOWE_COLUMNS = ['name', 'slug', 'icon', 'is_active', 'sort_order', 'featured_image', 'featured_image_is_cutout', 'hero_overlay_color', 'hero_overlay_opacity'];

    private const SEO_COLUMNS = ['meta_title', 'meta_description', 'area_served', 'published_at', 'is_popular'];

    /** Columns each tab persists, per type (`price` of a rental is derived from `price_per_day` by the model). */
    private const OWNED = [
        'rental' => [
            'podstawowe' => self::PODSTAWOWE_COLUMNS,
            'cena-i-magazyn' => ['price_per_day', 'price_per_hour', 'price_per_week', 'price_per_day_long', 'price_threshold_days', 'deposit_amount', 'price_on_request', 'quantity_total', 'rental_category_id', 'brand', 'price'],
            'specyfikacja' => ['metadata', 'features'],
            'tresc' => ['excerpt', 'body', 'content'],
            'seo-i-konwersja' => self::SEO_COLUMNS,
        ],
        'time_slot' => [
            'podstawowe' => self::PODSTAWOWE_COLUMNS,
            'cena-i-czas-trwania' => ['price', 'price_from', 'duration_minutes'],
            'tresc' => ['excerpt', 'body', 'content', 'features'],
            'seo-i-konwersja' => self::SEO_COLUMNS,
        ],
    ];

    /** Form state keys a tab owns that are not columns (display-only inputs). */
    private const EXTRA_STATE_KEYS = ['cena-i-czas-trwania' => ['duration_hours', 'duration_mins', 'duration_days']];

    /** @return array<string, array{0: string, 1: string}> */
    public static function tabCases(): array
    {
        $cases = [];

        foreach (['rental' => self::RENTAL_TABS, 'time_slot' => self::SLOT_TABS] as $type => $tabs) {
            foreach ($tabs as $tab) {
                $cases["{$type} / {$tab}"] = [$type, $tab];
            }
        }

        return $cases;
    }

    /** @return array<int, string> state keys a tab owns */
    private function ownedStateKeys(string $type, string $tab): array
    {
        return [...self::OWNED[$type][$tab], ...(self::EXTRA_STATE_KEYS[$tab] ?? [])];
    }

    // ---------------------------------------------------------------------------------------------
    // The core guarantee
    // ---------------------------------------------------------------------------------------------

    #[DataProvider('tabCases')]
    public function test_saving_a_tab_writes_exactly_its_own_columns_and_keeps_the_other_tabs_edits_in_the_form_only(string $type, string $tab): void
    {
        $service = $this->baseline($type);
        $sets = $this->editSets($type);
        $component = $this->applyEdits($this->openEdit($service), $sets);

        $stateBefore = $component->get('data');
        $rawBefore = $this->rawRow($service);

        $component->call('saveTab', $this->key($tab))->assertHasNoFormErrors();

        $rawAfter = $this->rawRow($service);
        $owned = self::OWNED[$type][$tab];

        foreach ($owned as $column) {
            $this->assertNotSame($rawBefore[$column], $rawAfter[$column], "saving `{$tab}` did not persist its column `{$column}`");
        }

        $this->assertSame(
            array_diff_key($rawBefore, array_flip($owned)),
            array_diff_key($rawAfter, array_flip($owned)),
            "saving `{$tab}` changed a column that belongs to another tab (raw, byte for byte)",
        );

        // The other tabs' edits are still in the form (and, by the assertion above, not in the DB).
        $stateAfter = $component->get('data');
        $ownedKeys = $this->ownedStateKeys($type, $tab);
        $this->assertSame(
            json_encode(array_diff_key($stateBefore, array_flip($ownedKeys))),
            json_encode(array_diff_key($stateAfter, array_flip($ownedKeys))),
            "saving `{$tab}` rewrote the form state of another tab",
        );

        foreach ($sets as $otherTab => $fields) {
            if ($otherTab === $tab) {
                continue;
            }

            $path = array_key_first($fields);
            if (! str_contains($path, '{first}') && is_scalar($fields[$path])) {
                $this->assertEquals($fields[$path], $component->get('data.'.$path), "the unsaved edit of `{$otherTab}` ({$path}) is gone from the form");
            }
        }
    }

    #[DataProvider('tabCases')]
    public function test_a_tab_save_without_edits_leaves_the_row_byte_identical(string $type, string $tab): void
    {
        $service = $this->baseline($type);
        $stocks = $this->stockRows($service);
        $before = $this->rawRow($service);

        $this->openEdit($service)->call('saveTab', $this->key($tab))->assertHasNoFormErrors();

        $this->assertSame($before, $this->rawRow($service));
        $this->assertSame($stocks, $this->stockRows($service));
    }

    // ---------------------------------------------------------------------------------------------
    // The tab map for the 5b UI
    // ---------------------------------------------------------------------------------------------

    #[DataProvider('types')]
    public function test_the_tab_save_map_lists_every_visible_tab_and_assigns_each_dehydrated_field_to_exactly_one(string $type): void
    {
        $service = $this->baseline($type);
        $page = $this->openEdit($service)->instance();
        $map = $page->getTabSaveMap();

        $expectedTabs = $type === 'rental' ? self::RENTAL_TABS : self::SLOT_TABS;
        $this->assertSame(array_map(fn (string $tab): string => $this->key($tab), $expectedTabs), array_keys($map));

        $all = array_merge(...array_column($map, 'paths'));
        $this->assertSame($all, array_values(array_unique($all)), 'a path is owned by two tabs');

        $fields = [];
        foreach ($page->getSchema('form')->getFlatFields(withHidden: false) as $name => $field) {
            if (! preg_match('/\.[0-9a-f]{8}-[0-9a-f]{4}-/', (string) $name) && $field->isDehydrated()) {
                $fields[] = (string) $name;
            }
        }

        // A rental's duration is edited nowhere: the Hidden in Podstawowe dehydrates, but no tab persists it.
        $expected = $type === 'rental' ? array_values(array_diff($fields, ['duration_minutes'])) : $fields;
        $this->assertEqualsCanonicalizing($expected, $all, 'a dehydrated field is owned by no tab (or a tab lists a path no field has)');

        $owner = fn (string $path): ?string => collect($map)->search(fn (array $entry): bool => in_array($path, $entry['paths'], true)) ?: null;
        $this->assertSame($type === 'rental' ? null : $this->key('cena-i-czas-trwania'), $owner('duration_minutes'), 'the ownership override moves duration_minutes out of Podstawowe');
        $this->assertSame('Treść', $map[$this->key('tresc')]['label']);
        $this->assertNotContains('duration_hours', $all, 'display-only inputs are not dehydrated');
    }

    public function test_the_rental_map_lists_the_repeater_not_its_rows(): void
    {
        $page = $this->openEdit($this->baseline('rental'))->instance();
        $paths = $page->getTabSaveMap()[$this->key('specyfikacja')]['paths'];

        $this->assertEqualsCanonicalizing(['metadata.specs', 'features'], $paths);
    }
}
