<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Seo;

use App\Models\Location;
use App\Support\Seo\LocalBusinessSchema;
use App\Support\Storefront\OpeningHoursEditor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class LocalBusinessSchemaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.timezone' => 'Europe/Warsaw']);
        $this->travelTo(CarbonImmutable::parse('2026-12-29 10:00', 'Europe/Warsaw'));
    }

    /** @param array<string, mixed> $attributes */
    private function branch(array $attributes = []): Location
    {
        $branch = new Location;
        $branch->name = 'Centrum';

        foreach ($attributes as $key => $value) {
            $branch->{$key} = $value;
        }

        return $branch;
    }

    /** @return array<string, mixed> */
    private function schema(Location $branch): array
    {
        return json_decode(LocalBusinessSchema::json($branch), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_a_full_branch_is_described_as_before(): void
    {
        $schema = $this->schema($this->branch([
            'street' => 'Leśna', 'building' => '7', 'postal_code' => '30-001', 'city' => 'Kraków',
            'phone' => '600 100 200', 'email' => 'biuro@example.pl', 'photo' => 'locations/a.jpg',
            'latitude' => '52.22970000', 'longitude' => '21.01220000',
            'opening_hours' => [['label' => 'Pon', 'hours' => '7-17'], ['label' => 'Dni robocze', 'hours' => '7-17']],
        ]));

        $this->assertSame([
            '@context' => 'https://schema.org',
            '@type' => 'LocalBusiness',
            'name' => 'Centrum',
            'address' => [
                '@type' => 'PostalAddress', 'streetAddress' => 'Leśna 7', 'postalCode' => '30-001',
                'addressLocality' => 'Kraków', 'addressCountry' => 'PL',
            ],
            'telephone' => '600 100 200',
            'email' => 'biuro@example.pl',
            'geo' => ['@type' => 'GeoCoordinates', 'latitude' => 52.2297, 'longitude' => 21.0122],
            'image' => Storage::url('locations/a.jpg'),
            'openingHoursSpecification' => [
                ['@type' => 'OpeningHoursSpecification', 'dayOfWeek' => 'https://schema.org/Monday', 'opens' => '07:00', 'closes' => '17:00'],
            ],
        ], $schema);
    }

    public function test_empty_values_are_left_out(): void
    {
        $this->assertSame(
            ['@context' => 'https://schema.org', '@type' => 'LocalBusiness', 'name' => 'Centrum'],
            $this->schema($this->branch(['latitude' => '52.22970000'])),
        );
    }

    public function test_exceptions_from_today_on_are_dated_entries_without_a_weekday(): void
    {
        $specs = $this->schema($this->branch(['opening_exceptions' => [
            ['date' => '2026-12-28', 'hours' => null],
            ['date' => '2027-06-01', 'hours' => '9-12'],
            ['date' => '2026-12-29', 'hours' => 'Zamknięte'],
            ['date' => '2026-12-31', 'hours' => null],
            ['date' => '2027-01-02', 'hours' => 'po uzgodnieniu'],
        ]]))['openingHoursSpecification'];

        $entry = fn (string $date, string $opens, string $closes): array => [
            '@type' => 'OpeningHoursSpecification', 'opens' => $opens, 'closes' => $closes,
            'validFrom' => $date, 'validThrough' => $date,
        ];

        $this->assertSame([
            $entry('2026-12-29', '00:00', '00:00'),
            $entry('2026-12-31', '00:00', '00:00'),
            $entry('2027-06-01', '09:00', '12:00'),
        ], $specs);
    }

    public function test_the_dated_entries_are_capped_like_the_editor(): void
    {
        $rows = array_map(
            fn (int $ahead): array => ['date' => now()->addDays($ahead)->format('Y-m-d'), 'hours' => null],
            range(0, OpeningHoursEditor::MAX_EXCEPTIONS + 9),
        );

        $specs = $this->schema($this->branch(['opening_exceptions' => $rows]))['openingHoursSpecification'];

        $this->assertCount(OpeningHoursEditor::MAX_EXCEPTIONS, $specs);
        // The nearest dates are the ones kept
        $this->assertSame('2026-12-29', $specs[0]['validFrom']);
    }

    public function test_tenant_text_cannot_close_the_script_tag(): void
    {
        $json = LocalBusinessSchema::json($this->branch(['name' => '</script><b>&', 'city' => 'Łódź']));

        $this->assertStringNotContainsString('<', $json);
        $this->assertStringNotContainsString('&', $json);
        $this->assertStringContainsString('Łódź', $json);
    }

    public function test_corrupt_stored_values_never_throw(): void
    {
        foreach ([
            'abc',
            ['abc', ['label' => ['x'], 'hours' => '7-17'], ['label' => 'Pon', 'hours' => ['y']], ['date' => ['z']]],
        ] as $stored) {
            $branch = $this->branch();
            $branch->setRawAttributes([
                'name' => 'Centrum',
                'opening_hours' => json_encode($stored),
                'opening_exceptions' => json_encode($stored),
            ]);

            $this->assertArrayNotHasKey('openingHoursSpecification', $this->schema($branch));
        }
    }
}
