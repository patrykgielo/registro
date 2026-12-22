<?php

declare(strict_types=1);

namespace Tests\Feature\Filament;

use App\Models\Location;
use App\Models\RentalCategory;
use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportTesting\Testable;
use Tests\TestCase;

/**
 * Shared fixtures of the per-tab save tests (STAGE 5a of the product form redesign, `SavesFormPerTab::saveTab()`).
 *
 * Not a test itself (the file name does NOT end in `Test.php`, so neither PHPUnit nor `scripts/ci/test-shards.sh`
 * treat it as one). The tests live in `ServiceFormPerTabSave{Ownership,AccessAndFeedback,DataIntegrity}Test`: one file
 * is the smallest unit ParaTest / the CI shards can spread over workers, so a single 1000-line class was the
 * floor of the whole CI run (split on 2026-12-22 from `ServiceFormPerTabSaveTest`, behaviour unchanged).
 *
 * Tab keys are the relative keys Filament builds (`<slug of the label>::data::tab`, the value of `?tab=`).
 */
abstract class ServiceFormPerTabSaveTestCase extends TestCase
{
    use RefreshDatabase, ServiceFormTestSupport;

    protected const RENTAL_TABS = ['podstawowe', 'cena-i-magazyn', 'specyfikacja', 'tresc', 'seo-i-konwersja'];

    protected const SLOT_TABS = ['podstawowe', 'cena-i-czas-trwania', 'tresc', 'seo-i-konwersja'];

    protected Location $primary;

    /** The category the edits move a rental to (created once: category slugs are unique per tenant). */
    protected ?RentalCategory $otherCategory = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpServiceFormTenant();
        $this->primary = $this->addLocation();
    }

    /** @return array<string, array{0: string}> */
    public static function types(): array
    {
        return ['rental' => ['rental'], 'time_slot' => ['time_slot']];
    }

    protected function key(string $tab): string
    {
        return $tab.'::data::tab';
    }

    /**
     * A service in the shape the first full save leaves it in (Builder blocks gain their default keys on the first
     * save), with a non-default value in every column no form field binds. Every value differs from `editSets()`.
     */
    protected function baseline(string $type, string $suffix = 'a'): Service
    {
        $common = [
            'name' => "Produkt {$suffix}",
            'slug' => "produkt-{$suffix}",
            'icon' => 'sparkles',
            'excerpt' => 'Opis początkowy',
            'is_active' => true,
            'sort_order' => 3,
            'featured_image' => 'services/featured/a.jpg',
            'hero_overlay_color' => '#000000',
            'hero_overlay_opacity' => 85,
            'body' => '<p>Początkowy opis</p>',
            'content' => [
                ['type' => 'cta', 'data' => ['heading' => 'Zadzwoń', 'button_url' => 'https://example.com']],
                ['type' => 'quote', 'data' => ['quote' => 'Cytat', 'author' => 'Autor']],
            ],
            'meta_title' => 'Meta początkowy',
            'meta_description' => 'Opis meta początkowy',
            'area_served' => 'Poznań',
            'published_at' => '2026-01-02 03:04:05',
            'average_rating' => 4.5,
            'total_reviews' => 12,
            'is_popular' => false,
            'booking_count_week' => 3,
            'features' => ['Cecha 1'],
        ];

        if ($type === 'rental') {
            $service = $this->rentalService($common + [
                'price' => 100,
                'price_per_day' => 100,
                'price_per_hour' => 15.5,
                'price_per_week' => 450,
                'price_per_day_long' => 80,
                'price_threshold_days' => 5,
                'deposit_amount' => 300,
                'price_on_request' => false,
                'quantity_total' => 4,
                'brand' => 'Bosch',
                'rental_category_id' => $this->category()->id,
                'metadata' => [
                    'specs' => [['label' => 'Moc', 'value' => '800', 'unit' => 'W']],
                    'image_sources' => [['file' => 'services/featured/a.jpg', 'credit' => 'Jan Kowalski']],
                    'extra_key' => 'keep me',
                ],
            ]);
            $this->setStock($service, $this->primary, 4);
        } else {
            $service = $this->timeSlotService($common + [
                'duration_minutes' => 60,
                'price' => 200,
                'price_from' => 150,
                'metadata' => ['prices_by_size' => ['s' => 100, 'm' => 150], 'available_for_mobile' => true],
            ]);
        }

        $this->fillUnboundColumns($service);
        $this->saveUnchanged($service);

        return $service;
    }

    /**
     * One non-default edit per field of every tab, grouped by tab. `{first}` stands for the key of the first Builder block.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function editSets(string $type, string $suffix = 'a'): array
    {
        $doc = fn (string $text): array => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];

        $sets = [
            'podstawowe' => [
                'name' => "Zmieniona nazwa {$suffix}", // unique per organization at the DB level
                'slug' => "zmieniony-slug-{$suffix}",
                'icon' => 'star',
                'is_active' => false,
                'sort_order' => 9,
                'featured_image' => ['f-1' => 'services/featured/b.jpg'],
                'hero_overlay_color' => '#112233',
                'hero_overlay_opacity' => '70',
            ],
            'tresc' => [
                'excerpt' => 'Nowy krótki opis',
                'body' => $doc('Nowy opis'),
                'content.{first}.data.heading' => 'Nowy nagłówek',
            ],
            'seo-i-konwersja' => [
                'meta_title' => 'Nowy meta tytuł',
                'meta_description' => 'Nowy meta opis',
                'area_served' => 'Kraków',
                'published_at' => '2026-03-04 10:20:00',
                'is_popular' => true,
            ],
        ];

        if ($type === 'rental') {
            $sets['cena-i-magazyn'] = [
                'price_per_day' => 150,
                'price_per_hour' => 20,
                'price_per_week' => 500,
                'price_per_day_long' => 90,
                'price_threshold_days' => 6,
                'deposit_amount' => 350,
                'price_on_request' => true,
                'quantity_total' => 9,
                'rental_category_id' => ($this->otherCategory ??= $this->category('Sprzęt ogrodniczy'))->id,
                'brand' => 'Makita',
            ];
            $sets['specyfikacja'] = [
                'metadata.specs' => [['label' => 'Waga', 'value' => '5', 'unit' => 'kg']],
                'features' => [['feature' => 'Nowa cecha']],
            ];
        } else {
            $sets['cena-i-czas-trwania'] = ['price' => 321, 'price_from' => 250.5, 'duration_hours' => 2, 'duration_mins' => 15];
            $sets['tresc']['features'] = [['feature' => 'Nowa cecha']];
        }

        return $sets;
    }

    /**
     * @param  array<string, array<string, mixed>>  $sets
     */
    protected function applyEdits(Testable $component, array $sets): Testable
    {
        $first = array_key_first($component->get('data.content') ?? []);

        foreach ($sets as $fields) {
            foreach ($fields as $path => $value) {
                $component->set('data.'.str_replace('{first}', (string) $first, $path), $value);
            }
        }

        return $component;
    }

    /** The row exactly as stored (no casts), minus `updated_at` - the byte-for-byte view. @return array<string, mixed> */
    protected function rawRow(Service|int $service): array
    {
        $row = (array) DB::table('services')->where('id', $service instanceof Service ? $service->id : $service)->first();
        unset($row['updated_at']);

        return $row;
    }
}
