<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Location;
use App\Support\ContentGridResolver;
use App\Support\Seo\LocalBusinessSchema;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * Faza 1, step 1.7 (plan-wdrozenia.md): locations displayed on CMS pages via
 * the existing "Siatka treści" block. Every field on Location is optional
 * (backfill can create a location with an empty address, see LocationFactory
 * and the migration in step 1.6) — this pins that x-ios.location-card never
 * throws and never leaves a dangling empty affordance (no img tag with no
 * src, no tel: link with nothing to call, no map link with nothing to map)
 * when a field is absent.
 */
class LocationCardComponentTest extends TestCase
{
    use RefreshDatabase;

    public function test_renders_with_every_optional_field_present(): void
    {
        $longDescription = 'Nasz oddział w centrum miasta obsługuje wynajem sprzętu budowlanego '
            .'oraz ogrodniczego dla klientów indywidualnych i firm z całego regionu na miejscu.';
        $this->assertGreaterThan(120, strlen($longDescription), 'fixture must exceed the Str::limit(120) truncation point');

        $location = Location::factory()->create([
            'name' => 'Warszawa Centrala',
            'code' => 'WAW',
            'email' => 'warszawa@example.test',
            'description' => $longDescription,
            'street' => 'Marszałkowska',
            'building' => '1',
            'postal_code' => '00-001',
            'city' => 'Warszawa',
            'phone' => '+48 22 123 45 67',
            'latitude' => 52.2297,
            'longitude' => 21.0122,
            'photo' => 'locations/1/photo.jpg',
            'gallery' => [
                'locations/1/gallery/1.jpg',
                'locations/1/gallery/2.jpg',
                'locations/1/gallery/3.jpg',
                'locations/1/gallery/4.jpg',
                'locations/1/gallery/5.jpg',
            ],
            'opening_hours' => [
                ['label' => 'Pon–Pt', 'hours' => '7:00–17:00'],
                ['label' => 'Sob', 'hours' => 'Zamknięte'],
            ],
        ]);

        $html = Blade::render('<x-ios.location-card :location="$location" />', ['location' => $location]);

        $this->assertStringContainsString('Warszawa Centrala', $html);
        $this->assertStringContainsString('Marszałkowska 1', $html);
        $this->assertStringContainsString('00-001 Warszawa', $html);
        // Consecutive equal days are joined under full day names
        $this->assertStringContainsString(__('storefront.hours.day_range', [
            'from' => __('storefront.hours.days.monday'), 'to' => __('storefront.hours.days_to.friday'),
        ]), $html);
        $this->assertStringContainsString('7:00–17:00', $html);
        $this->assertStringContainsString(__('storefront.hours.days.saturday'), $html);
        $this->assertStringContainsString('Zamknięte', $html);
        $this->assertStringContainsString('tel:+48221234567', $html);
        // Coordinates present → map link must use them, not a text address query.
        $this->assertStringContainsString('destination=52.2297%2C21.0122', $html);
        $this->assertStringContainsString('photo.jpg', $html);
        // The dead Tailwind class found in x-cms.card (project_dead_primary_scale
        // memory) must not be repeated here.
        $this->assertStringNotContainsString('text-primary-', $html);

        // code → badge next to the name.
        $this->assertStringContainsString('WAW', $html);

        // email → mailto: action alongside phone/map.
        $this->assertStringContainsString('mailto:warszawa@example.test', $html);

        // description → truncated to Str::limit(..., 120), not the full sentence.
        $this->assertStringContainsString(\Illuminate\Support\Str::limit($longDescription, 120), $html);
        $this->assertStringNotContainsString($longDescription, $html);

        // gallery → 4-thumbnail preview strip (not all 5) plus a "+1" remainder badge.
        $this->assertSame(4, substr_count($html, 'gallery/'), 'only the first 4 gallery images should render as thumbnails');
        $this->assertStringContainsString('+1', $html);
        $this->assertStringNotContainsString('gallery/5.jpg', $html);
    }

    public function test_renders_without_throwing_when_every_optional_field_is_empty(): void
    {
        $location = Location::factory()->create([
            'name' => 'Nowy Oddział',
            'code' => null,
            'email' => null,
            'description' => '',
            'gallery' => [],
            'street' => null,
            'building' => null,
            'postal_code' => null,
            'city' => null,
            'phone' => null,
            'latitude' => null,
            'longitude' => null,
            'photo' => null,
            'opening_hours' => null,
        ]);

        $html = Blade::render('<x-ios.location-card :location="$location" />', ['location' => $location]);

        $this->assertStringContainsString('Nowy Oddział', $html);
        // No image tag at all — not an <img> with an empty/placeholder src.
        $this->assertStringNotContainsString('<img', $html);
        // No dangling tel:/maps link when there is nothing to call or map.
        $this->assertStringNotContainsString('tel:', $html);
        $this->assertStringNotContainsString('google.com/maps', $html);
        // No dangling mailto: link, no empty code badge, no empty description
        // paragraph, no empty gallery grid — only-name-and-address must not
        // leave any of the four new sections as a hollow shell.
        $this->assertStringNotContainsString('mailto:', $html);
        $this->assertStringNotContainsString('rounded-full px-2 py-0.5', $html);
        $this->assertStringNotContainsString('role="group"', $html);
    }

    public function test_falls_back_to_address_based_map_link_when_coordinates_are_missing(): void
    {
        $location = Location::factory()->create([
            'name' => 'Kraków Filia',
            'street' => 'Floriańska',
            'building' => '5',
            'postal_code' => '31-019',
            'city' => 'Kraków',
            'phone' => null,
            'latitude' => null,
            'longitude' => null,
            'photo' => null,
            'opening_hours' => null,
        ]);

        $html = Blade::render('<x-ios.location-card :location="$location" />', ['location' => $location]);

        $this->assertStringContainsString('google.com/maps/dir/?api=1', $html);
        $this->assertStringContainsString('destination='.rawurlencode('Floriańska 5'), $html);
        $this->assertStringNotContainsString('tel:', $html);
    }

    /**
     * A Repeater field mid-edit in the panel (or data created before a shape
     * change) can hand back rows where one of the two sub-fields is blank —
     * dark-theme.md/filament-resources.md both call this out as a recurring
     * class of bug for Repeater-backed JSON. Must not render a bare em-dash
     * or throw an "Undefined array key" warning.
     */
    public function test_opening_hours_entry_with_a_blank_sub_field_does_not_crash(): void
    {
        $location = Location::factory()->create([
            'name' => 'Wrocław Oddział',
            'opening_hours' => [
                ['label' => 'Pon–Pt', 'hours' => ''],
                ['label' => '', 'hours' => ''],
            ],
        ]);

        $html = Blade::render('<x-ios.location-card :location="$location" />', ['location' => $location]);

        $this->assertStringContainsString('Pon–Pt', $html);
    }

    public function test_dark_variant_uses_the_dark_theme_tokens(): void
    {
        $location = Location::factory()->create(['phone' => '500 100 200']);

        $html = Blade::render(
            '<x-ios.location-card :location="$location" :dark="true" />',
            ['location' => $location]
        );

        $this->assertStringContainsString('branch-card--dark', $html);
        $this->assertStringContainsString('service-card-dark', $html);
        // Colours come from tokens, never a literal
        $this->assertDoesNotMatchRegularExpression('~#[0-9a-f]{6}\b~i', $html);
    }

    /**
     * Closes the loop end-to-end: the resolver registers 'locations', and
     * the content-grid block actually dispatches it to x-ios.location-card
     * rather than falling through to x-cms.card (which cannot render an
     * address/phone/hours at all — see card.blade.php's $item->title ??
     * $item->name / $item->excerpt ?? $item->body only).
     */
    public function test_content_grid_block_dispatches_locations_to_the_location_card(): void
    {
        $location = Location::factory()->create(['name' => 'Poznań Magazyn', 'phone' => null, 'photo' => null]);

        $data = [
            'content_type' => 'locations',
            'content_items' => [(string) $location->id],
            'columns' => '3',
        ];

        $html = Blade::render('<x-content-blocks.content-grid :data="$data" />', ['data' => $data]);

        $this->assertStringContainsString('Poznań Magazyn', $html);
        $this->assertStringContainsString('branch-card', $html);
    }

    /**
     * Requirement: visible h4 "Godziny otwarcia" heading, programmatically
     * tied to the hours list via aria-labelledby, unique id per location.
     */
    public function test_renders_hours_heading_wired_to_the_list_via_aria_labelledby(): void
    {
        $location = Location::factory()->create([
            'opening_hours' => [
                ['label' => 'Pon–Pt', 'hours' => '7:00–17:00'],
            ],
        ]);

        $html = Blade::render('<x-ios.location-card :location="$location" />', ['location' => $location]);

        $expectedId = 'location-hours-heading-'.$location->id;

        $this->assertStringContainsString('Godziny otwarcia', $html);
        $this->assertStringContainsString('<h4 id="'.$expectedId.'"', $html);
        $this->assertStringContainsString('aria-labelledby="'.$expectedId.'"', $html);
    }

    /**
     * Two cards on the same CMS page (content-grid loop) must not collide on
     * the same id — heading ids are keyed by the real location id.
     */
    public function test_hours_heading_ids_are_unique_across_multiple_cards_on_one_page(): void
    {
        $first = Location::factory()->create(['opening_hours' => [['label' => 'Pon', 'hours' => '7:00-17:00']]]);
        $second = Location::factory()->create(['opening_hours' => [['label' => 'Wt', 'hours' => '7:00-17:00']]]);

        $html = Blade::render(
            '<x-ios.location-card :location="$first" /><x-ios.location-card :location="$second" />',
            ['first' => $first, 'second' => $second]
        );

        $this->assertStringContainsString('location-hours-heading-'.$first->id, $html);
        $this->assertStringContainsString('location-hours-heading-'.$second->id, $html);
        $this->assertNotSame($first->id, $second->id);
    }

    public function test_no_hours_heading_or_empty_section_when_location_has_no_hours(): void
    {
        $location = Location::factory()->create(['opening_hours' => null]);

        $html = Blade::render('<x-ios.location-card :location="$location" />', ['location' => $location]);

        $this->assertStringNotContainsString('Godziny otwarcia', $html);
        $this->assertStringNotContainsString('<h4', $html);
        $this->assertStringNotContainsString('aria-labelledby', $html);
    }

    /**
     * <time> is only used for an hours value that parses as an unambiguous
     * range (OpeningHoursParserTest pins the grammar) — "Zamknięte" stays
     * plain text, never wrapped or reformatted.
     */
    public function test_time_element_wraps_only_unambiguous_hour_ranges(): void
    {
        $location = Location::factory()->create([
            'opening_hours' => [
                ['label' => 'Pon–Pt', 'hours' => '7:00–17:00'],
                ['label' => 'Sob', 'hours' => 'Zamknięte'],
            ],
        ]);

        $html = Blade::render('<x-ios.location-card :location="$location" />', ['location' => $location]);

        $this->assertStringContainsString('<time>7:00–17:00</time>', $html);
        $this->assertStringNotContainsString('<time>Zamknięte</time>', $html);
        $this->assertStringContainsString('Zamknięte', $html);
    }

    /**
     * Structured data: unambiguous label+hours pair becomes an
     * openingHoursSpecification entry, address/phone/email/geo/image are
     * always emitted when present regardless of the hours outcome.
     */
    public function test_structured_data_emits_opening_hours_specification_for_unambiguous_entry(): void
    {
        $location = Location::factory()->create([
            'name' => 'Gdańsk Filia',
            'street' => 'Długa',
            'building' => '10',
            'postal_code' => '80-001',
            'city' => 'Gdańsk',
            'phone' => '+48 58 123 45 67',
            'email' => 'gdansk@example.test',
            'latitude' => 54.3520,
            'longitude' => 18.6466,
            'photo' => 'locations/2/photo.jpg',
            'opening_hours' => [
                ['label' => 'Pon–Pt', 'hours' => '7:00–17:00'],
            ],
        ]);

        $html = Blade::render('<x-ios.location-card :location="$location" />', ['location' => $location]);

        $this->assertStringContainsString('"@type":"LocalBusiness"', $html);
        $this->assertStringContainsString('"name":"Gdańsk Filia"', $html);
        $this->assertStringContainsString('"streetAddress":"Długa 10"', $html);
        $this->assertStringContainsString('"telephone":"+48 58 123 45 67"', $html);
        $this->assertStringContainsString('"email":"gdansk@example.test"', $html);
        $this->assertStringContainsString('"latitude":54.352', $html);
        $this->assertStringContainsString('"openingHoursSpecification"', $html);
        // JSON_UNESCAPED_SLASHES is deliberate here (see location-card.blade.php) — slashes
        // stay literal, not "\/", unlike ServiceController's schema which doesn't set that flag.
        $this->assertStringContainsString('"dayOfWeek":"https://schema.org/Monday"', $html);
        $this->assertStringContainsString('"opens":"07:00"', $html);
        $this->assertStringContainsString('"closes":"17:00"', $html);
    }

    /**
     * Ambiguous label ("Dni robocze") or hours ("na telefon") must NOT
     * fabricate an openingHoursSpecification, but the rest of the
     * LocalBusiness data (name, address, phone) still comes through.
     */
    public function test_structured_data_omits_opening_hours_specification_for_ambiguous_entries(): void
    {
        $location = Location::factory()->create([
            'name' => 'Łódź Magazyn',
            'street' => 'Piotrkowska',
            'building' => '50',
            'postal_code' => '90-001',
            'city' => 'Łódź',
            'phone' => '+48 42 999 88 77',
            'opening_hours' => [
                ['label' => 'Dni robocze', 'hours' => '7:00-17:00'],
                ['label' => 'Pon', 'hours' => 'na telefon'],
            ],
        ]);

        $html = Blade::render('<x-ios.location-card :location="$location" />', ['location' => $location]);

        $this->assertStringNotContainsString('openingHoursSpecification', $html);
        $this->assertStringContainsString('"name":"Łódź Magazyn"', $html);
        $this->assertStringContainsString('"streetAddress":"Piotrkowska 50"', $html);
        $this->assertStringContainsString('"telephone":"+48 42 999 88 77"', $html);
    }

    /**
     * A location without any of the optional structured-data fields still
     * emits a minimal, valid LocalBusiness block (name only) — never an
     * empty/malformed script tag.
     */
    public function test_structured_data_still_emits_minimal_schema_when_every_optional_field_is_absent(): void
    {
        $location = Location::factory()->create([
            'name' => 'Bez Danych',
            'street' => null,
            'building' => null,
            'postal_code' => null,
            'city' => null,
            'phone' => null,
            'email' => null,
            'latitude' => null,
            'longitude' => null,
            'photo' => null,
            'opening_hours' => null,
        ]);

        $html = Blade::render('<x-ios.location-card :location="$location" />', ['location' => $location]);

        $this->assertStringContainsString('<script type="application/ld+json">', $html);
        $this->assertStringContainsString('"name":"Bez Danych"', $html);
        $this->assertStringNotContainsString('"address"', $html);
        $this->assertStringNotContainsString('"telephone"', $html);
        $this->assertStringNotContainsString('"openingHoursSpecification"', $html);
    }

    /**
     * A tenant-controlled field containing a literal "</script>" sequence
     * must not be able to terminate the JSON-LD script block early — the
     * hex encoding of "<" and "&" is the only thing standing between free
     * tenant text and script injection here.
     */
    public function test_structured_data_neutralises_a_closing_script_tag_in_tenant_text(): void
    {
        $name = 'Wrocław <!--</script><script>alert(1)</script> & Syn';
        $location = Location::factory()->create(['name' => $name]);

        $html = Blade::render('<x-ios.location-card :location="$location" />', ['location' => $location]);

        $this->assertStringNotContainsString('</script><script>alert(1)</script>', $html);
        $this->assertSame(1, preg_match('~<script type="application/ld\+json">(.*?)</script>~s', $html, $json));
        $this->assertStringNotContainsString('<', $json[1]);
        $this->assertStringNotContainsString('&', $json[1]);
        $this->assertStringContainsString('\u003C/script\u003E', $json[1]);
        $this->assertSame($name, json_decode($json[1], true, flags: JSON_THROW_ON_ERROR)['name']);
    }

    public function test_two_numbers_in_one_field_dial_the_first(): void
    {
        $location = Location::factory()->create(['phone' => '22 100 20 30 / 600 100 200']);

        $html = Blade::render('<x-ios.location-card :location="$location" />', ['location' => $location]);

        $this->assertStringContainsString('href="tel:221002030"', $html);
        $this->assertSame(1, substr_count($html, 'href="tel:'));
        $this->assertStringContainsString('22 100 20 30 / 600 100 200', $html);
    }

    public function test_a_phone_field_without_digits_is_text_not_a_link(): void
    {
        $location = Location::factory()->create(['phone' => 'infolinia']);

        $html = Blade::render('<x-ios.location-card :location="$location" />', ['location' => $location]);

        $this->assertStringContainsString('infolinia', $html);
        $this->assertStringNotContainsString('href="tel:', $html);
    }

    // ── 6D ──

    /**
     * @param  array<string, mixed>  $state
     * @return array{string, DOMXPath, Location}
     */
    private function card(array $state = [], string $attributes = ''): array
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-29 10:00', 'Europe/Warsaw'));
        $location = Location::factory()->create($state + [
            'name' => 'Oddział Północ',
            'code' => null,
            'email' => null,
            'description' => '',
            'gallery' => [],
            'street' => 'Leśna',
            'building' => '7',
            'postal_code' => '30-001',
            'city' => 'Kraków',
            'phone' => '600 100 200',
            'latitude' => null,
            'longitude' => null,
            'photo' => null,
            'opening_hours' => [['label' => 'Pon-Pt', 'hours' => '7:00-17:00'], ['label' => 'Sobota', 'hours' => '8:00-12:00']],
            'opening_note' => null,
            'opening_exceptions' => null,
        ]);

        $html = Blade::render('<x-ios.location-card :location="$location" '.$attributes.' />', ['location' => $location]);

        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument;
        $document->loadHTML('<?xml encoding="utf-8"?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return [$html, new DOMXPath($document), $location];
    }

    private function classed(string $class): string
    {
        return "contains(concat(' ', normalize-space(@class), ' '), ' {$class} ')";
    }

    private function textOf(DOMXPath $dom, string $query): string
    {
        return trim((string) preg_replace('~\s+~u', ' ', $dom->query($query)->item(0)?->textContent ?? ''));
    }

    /** @return list<array<string, ?string>> */
    private function exceptionRows(): array
    {
        return [
            ['date' => '2026-12-31', 'hours' => '7:00–13:00', 'reason' => 'Sylwester'],
            ['date' => '2027-01-01', 'hours' => '', 'reason' => 'Nowy Rok'],
            ['date' => '2027-01-04', 'hours' => '8:00-12:00', 'reason' => null],
        ];
    }

    public function test_the_parts_of_the_card_come_in_the_agreed_order(): void
    {
        [$html] = $this->card([
            'photo' => 'locations/1/photo.jpg',
            'code' => 'KRK',
            'email' => 'polnoc@example.test',
            'description' => 'Opis oddziału',
            'opening_exceptions' => $this->exceptionRows(),
            'opening_note' => 'Dopisek do godzin',
            'gallery' => ['locations/1/gallery/1.jpg'],
        ], ':selected="true"');

        $previous = -1;

        foreach (['photo.jpg', __('storefront.branch.yours'), '<h3', 'KRK</span>', 'contact-dot', '<address', 'mailto:',
            'Opis oddziału', 'class="branch-hours', 'class="branch-exceptions', 'Dopisek do godzin', 'gallery/1.jpg',
            'href="tel:', 'google.com/maps'] as $part) {
            $position = strpos($html, $part);
            $this->assertNotFalse($position, $part);
            $this->assertGreaterThan($previous, $position, $part.' is out of order');
            $previous = $position;
        }
    }

    public function test_every_card_prints_the_same_rows_so_neighbours_line_up(): void
    {
        $rows = './/article/div[not('.$this->classed('branch-card__group').')] | .//article/div['.$this->classed('branch-card__group').']/div';

        [, $bare] = $this->card(['phone' => null, 'street' => null, 'building' => null, 'postal_code' => null, 'city' => null, 'opening_hours' => null]);
        [, $full] = $this->card(['photo' => 'locations/1/photo.jpg', 'email' => 'a@example.test', 'opening_exceptions' => $this->exceptionRows()]);

        $this->assertSame(12, $bare->query($rows)->length);
        $this->assertSame(12, $full->query($rows)->length);
        $this->assertStringContainsString('grid-row: span 12;', (string) file_get_contents(resource_path('css/branch-card.css')));
    }

    public function test_the_week_shows_short_labels_and_reads_the_full_ones_to_screen_readers(): void
    {
        [, $dom] = $this->card();

        $range = './/table['.$this->classed('branch-hours').']//tr[1]/th';
        $this->assertSame('Pon. – pt.', $this->textOf($dom, $range.'/span[@aria-hidden="true"]'));
        $this->assertSame('Poniedziałek – piątek', $this->textOf($dom, $range.'/span[@class="sr-only"]'));
        // A single day is printed once, not twice
        $this->assertSame(__('storefront.hours.days.saturday'), $this->textOf($dom, './/table['.$this->classed('branch-hours').']//tr[2]/th'));
        // Known labels never wrap
        $this->assertSame(1, $dom->query('.//table['.$this->classed('branch-hours--readable').']')->length);
    }

    public function test_rows_shown_as_typed_may_wrap(): void
    {
        [, $dom] = $this->card(['opening_hours' => [['label' => 'Dni robocze i co druga sobota miesiąca', 'hours' => 'po telefonie']]]);

        $this->assertSame(1, $dom->query('.//table['.$this->classed('branch-hours').']')->length);
        $this->assertSame(0, $dom->query('.//table['.$this->classed('branch-hours--readable').']')->length);
    }

    public function test_upcoming_exceptions_stand_under_the_week(): void
    {
        [$html, $dom] = $this->card(['opening_exceptions' => $this->exceptionRows()]);

        $table = './/table['.$this->classed('branch-exceptions').']';
        $this->assertSame(__('storefront.branch.exceptions'), $this->textOf($dom, $table.'/caption'));
        $this->assertSame('Sylwester czw. 31 grudnia', $this->textOf($dom, $table.'//tr[1]/th'));
        $this->assertSame('7:00–13:00', $this->textOf($dom, $table.'//tr[1]/td/time'));
        $this->assertSame(__('storefront.hours.closed'), $this->textOf($dom, $table.'//tr[2]/td[@class="is-closed"]'));
        // Without a reason the date is the row's name, printed once
        $this->assertSame('pon. 4 stycznia', $this->textOf($dom, $table.'//tr[3]/th'));
        $this->assertLessThan(strpos($html, 'class="branch-exceptions'), strpos($html, 'class="branch-hours'));
    }

    public function test_no_exception_list_without_upcoming_exceptions(): void
    {
        [$html] = $this->card(['opening_exceptions' => [['date' => '2026-12-01', 'hours' => '', 'reason' => 'Dawno']]]);

        $this->assertStringNotContainsString('<table class="branch-exceptions', $html);
    }

    public function test_the_phone_is_the_main_button_and_the_route_the_second(): void
    {
        [, $dom] = $this->card();

        $buttons = $dom->query('.//a['.$this->classed('branch-button').']');
        $this->assertSame(2, $buttons->length);
        $phone = $buttons->item(0);
        $route = $buttons->item(1);

        $this->assertSame('tel:600100200', $phone->getAttribute('href'));
        $this->assertSame('600 100 200', trim($phone->textContent));
        $this->assertSame(__('storefront.branch.call_label', ['phone' => '600 100 200', 'branch' => 'Oddział Północ']), $phone->getAttribute('aria-label'));
        $this->assertStringContainsString('bg-(--brand-fill,var(--color-brand))', $phone->getAttribute('class'));
        $this->assertStringContainsString('text-(--brand-on-fill,var(--color-text-inverse))', $phone->getAttribute('class'));

        $this->assertStringStartsWith('https://www.google.com/maps/dir/?api=1&destination=', $route->getAttribute('href'));
        $this->assertSame(__('storefront.branch.route_label', ['branch' => 'Oddział Północ']), $route->getAttribute('aria-label'));
        $this->assertSame('_blank', $route->getAttribute('target'));
        $this->assertSame('noopener noreferrer', $route->getAttribute('rel'));
        $this->assertStringContainsString(__('storefront.branch.route'), $route->textContent);
        $this->assertStringNotContainsString('bg-(--brand-fill', $route->getAttribute('class'));
    }

    public function test_without_a_phone_only_the_route_is_left(): void
    {
        [, $dom] = $this->card(['phone' => null]);

        $buttons = $dom->query('.//a['.$this->classed('branch-button').']');
        $this->assertSame(1, $buttons->length);
        $this->assertStringContainsString('google.com/maps/dir', $buttons->item(0)->getAttribute('href'));
    }

    public function test_without_an_address_and_coordinates_there_is_no_route_button(): void
    {
        [$html, $dom] = $this->card(['street' => null, 'building' => null, 'postal_code' => null, 'city' => null]);

        $this->assertSame(1, $dom->query('.//a['.$this->classed('branch-button').']')->length);
        $this->assertStringNotContainsString('google.com/maps', $html);
    }

    public function test_the_selected_branch_is_marked_on_the_photo(): void
    {
        [, $dom] = $this->card(['photo' => 'locations/1/photo.jpg'], ':selected="true"');

        $this->assertSame(__('storefront.branch.yours'), $this->textOf($dom, './/div['.$this->classed('branch-card__photo').']/p'));
        $this->assertStringNotContainsString(__('storefront.branch.yours'), $this->textOf($dom, './/div['.$this->classed('branch-card__details').']'));
    }

    public function test_without_a_photo_the_mark_stands_above_the_name(): void
    {
        [$html, $dom] = $this->card([], ':selected="true"');

        $this->assertSame(__('storefront.branch.yours'), $this->textOf($dom, './/div['.$this->classed('branch-card__details').']/div[1]/p'));
        $this->assertLessThan(strpos($html, '<h3'), strpos($html, __('storefront.branch.yours')));
        // And no box stands in for the missing photo
        $this->assertStringNotContainsString('class="branch-card__photo', $html);
    }

    public function test_an_unselected_branch_is_not_marked(): void
    {
        [$html] = $this->card(['photo' => 'locations/1/photo.jpg']);

        $this->assertStringNotContainsString(__('storefront.branch.yours'), $html);
    }

    public function test_the_photo_is_described(): void
    {
        [, $dom] = $this->card(['photo' => 'locations/1/photo.jpg']);

        $this->assertSame(__('storefront.branch.photo', ['branch' => 'Oddział Północ']), $dom->query('.//img')->item(0)->getAttribute('alt'));
    }

    public function test_the_wide_card_brings_its_own_container_for_the_column_layout(): void
    {
        [, $dom] = $this->card(['photo' => 'locations/1/photo.jpg'], 'wide');

        $this->assertSame(1, $dom->query('.//div[@class="branch-wide"]/article['.$this->classed('branch-card--wide').']')->length);
        $this->assertSame(0, $dom->query('.//article['.$this->classed('branch-card--no-hours').']')->length);

        [, $bare] = $this->card(['opening_hours' => null], 'wide');

        $this->assertSame(1, $bare->query('.//article['.$this->classed('branch-card--no-hours').']['.$this->classed('branch-card--no-photo').']')->length);
    }

    public function test_a_wide_card_with_nothing_about_hours_prints_no_hours_column(): void
    {
        [, $with] = $this->card([], 'wide');
        [, $without] = $this->card(['opening_hours' => null], 'wide');

        $hours = './/div['.$this->classed('branch-card__hours').']';
        $this->assertSame(1, $with->query($hours)->length);
        // An empty wrapper would still claim a grid area and open an empty track beside the photo
        $this->assertSame(0, $without->query($hours)->length);
    }

    public function test_a_corrupt_gallery_shows_only_the_stored_paths(): void
    {
        [$html, $dom] = $this->card(['gallery' => [['nested.jpg'], 'locations/1/gallery/a.jpg', '', 5, null]]);

        $this->assertSame(1, $dom->query('.//img')->length);
        $this->assertStringContainsString('gallery/a.jpg', $html);
        $this->assertStringNotContainsString('+', $this->textOf($dom, './/div[@role="group"]'));
    }

    public function test_an_address_cannot_add_fields_to_the_mail_link(): void
    {
        [, $dom] = $this->card(['email' => 'x?bcc=a@b.com']);

        $this->assertSame('mailto:x%3Fbcc%3Da@b.com', $dom->query('.//a[starts-with(@href, "mailto:")]')->item(0)->getAttribute('href'));
    }

    public function test_the_structured_data_is_the_shared_one(): void
    {
        [$html, , $location] = $this->card(['opening_exceptions' => $this->exceptionRows()]);

        $this->assertStringContainsString('<script type="application/ld+json">'.LocalBusinessSchema::json($location).'</script>', $html);
    }

    public function test_resolver_and_card_agree_on_what_a_tenant_without_website_module_cannot_pick(): void
    {
        // Sanity check that the registry entry this component depends on
        // is wired the way plan-wdrozenia.md step 1.7 specifies (module
        // gate on 'website', not left ungated).
        $types = ContentGridResolver::availableContentTypes(
            \App\Models\Organization::factory()->create([
                'booking_type' => 'time_slot',
                'industry' => null,
                'settings' => ['modules' => ['website' => false]],
            ])
        );

        $this->assertArrayNotHasKey('locations', $types);
    }
}
