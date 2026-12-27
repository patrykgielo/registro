<?php

namespace Tests\Unit\Models;

use App\Enums\ServiceType;
use App\Models\Rental;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\User;
use App\Services\RentalAvailabilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_service_type_is_time_slot(): void
    {
        $service = Service::factory()->create();

        $this->assertEquals(ServiceType::TimeSlot, $service->service_type);
    }

    public function test_item_rental_factory_state(): void
    {
        $service = Service::factory()->itemRental()->create();

        $this->assertEquals(ServiceType::ItemRental, $service->service_type);
        $this->assertNotNull($service->price_per_day);
        $this->assertNotNull($service->quantity_total);
        $this->assertEquals(0, $service->duration_minutes);
    }

    public function test_scope_rentable_filters_item_rental(): void
    {
        Service::factory()->create(['service_type' => ServiceType::TimeSlot]);
        Service::factory()->itemRental()->create();
        Service::factory()->itemRental()->create();

        $this->assertCount(2, Service::rentable()->get());
    }

    public function test_scope_bookable_filters_time_slot(): void
    {
        Service::factory()->create(['service_type' => ServiceType::TimeSlot]);
        Service::factory()->create(['service_type' => ServiceType::TimeSlot]);
        Service::factory()->itemRental()->create();

        $this->assertCount(2, Service::bookable()->get());
    }

    public function test_category_relationship(): void
    {
        $category = RentalCategory::factory()->create();
        // The category must belong to the item's organization (Service refuses a foreign one on create).
        $service = Service::factory()->itemRental()->create([
            'organization_id' => $category->organization_id,
            'rental_category_id' => $category->id,
        ]);

        $this->assertInstanceOf(RentalCategory::class, $service->category);
        $this->assertEquals($category->id, $service->category->id);
    }

    public function test_rentals_relationship(): void
    {
        $service = Service::factory()->itemRental()->create();
        $customer = User::factory()->create();

        Rental::factory()->create([
            'service_id' => $service->id,
            'customer_id' => $customer->id,
        ]);

        $this->assertCount(1, $service->rentals);
    }

    public function test_formatted_rental_price_day_only(): void
    {
        $service = Service::factory()->itemRental()->create([
            'price_per_day' => 100.00,
            'price_per_hour' => null,
            'price_per_week' => null,
        ]);

        $this->assertEquals('100,00 zł/dzień', $service->formatted_rental_price);
    }

    public function test_formatted_rental_price_all_units(): void
    {
        $service = Service::factory()->itemRental()->create([
            'price_per_day' => 100.00,
            'price_per_hour' => 15.00,
            'price_per_week' => 600.00,
        ]);

        $this->assertEquals('100,00 zł/dzień | 15,00 zł/godz | 600,00 zł/tydz', $service->formatted_rental_price);
    }

    public function test_time_slot_service_has_duration(): void
    {
        $service = Service::factory()->create([
            'service_type' => ServiceType::TimeSlot,
            'duration_minutes' => 120,
        ]);

        $this->assertEquals('2 godz', $service->formatted_duration);
    }

    public function test_auto_generates_slug_from_name(): void
    {
        $service = Service::factory()->create([
            'name' => 'Wiertarka udarowa BOSCH',
            'slug' => null,
        ]);

        $this->assertEquals('wiertarka-udarowa-bosch', $service->slug);
    }

    public function test_route_key_name_is_slug(): void
    {
        $service = new Service;

        $this->assertEquals('slug', $service->getRouteKeyName());
    }

    public function test_service_type_is_immutable_after_creation(): void
    {
        $service = Service::factory()->itemRental()->create();

        $service->update(['service_type' => ServiceType::TimeSlot]);
        $service->refresh();

        $this->assertEquals(ServiceType::ItemRental, $service->service_type);
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function polishDurations(): array
    {
        // Days carry a no-break space so a line break cannot split "3 / dni"; hours and minutes keep the plain space they always had.
        return [
            '1440 min is one day, singular (it printed "1 dni" while $days was a float)' => [1440, "1\u{00A0}dzień"],
            '1500 min is a day and an hour' => [1500, "1\u{00A0}dzień, 1 godz"],
            '2880 min is two days, 2-4 form' => [2880, "2\u{00A0}dni"],
            '34560 min is 24 days, the form follows the last digit' => [34560, "24\u{00A0}dni"],
            '0 min' => [0, '0 min'],
        ];
    }

    #[DataProvider('polishDurations')]
    public function test_formatted_duration_in_polish(int $minutes, string $expected): void
    {
        app()->setLocale('pl');
        $service = new Service;
        $service->duration_minutes = $minutes;

        $this->assertSame($expected, $service->formatted_duration);
    }

    public function test_formatted_duration_in_english(): void
    {
        app()->setLocale('en');
        $service = new Service;

        $service->duration_minutes = 1440;
        $this->assertSame("1\u{00A0}day", $service->formatted_duration);

        $service->duration_minutes = 2910;
        $this->assertSame("2\u{00A0}days, 30 min", $service->formatted_duration);

        $service->duration_minutes = 90;
        $this->assertSame('1 h, 30 min', $service->formatted_duration);
    }

    public function test_formatted_duration_returns_null_when_duration_is_null(): void
    {
        $service = new Service;
        $service->duration_minutes = null;

        $this->assertNull($service->formatted_duration);
    }

    public function test_formatted_duration_returns_zero_min_for_rental(): void
    {
        $service = Service::factory()->itemRental()->create();

        $this->assertEquals('0 min', $service->formatted_duration);
    }

    public function test_formatted_rental_price_returns_null_when_no_price(): void
    {
        $service = Service::factory()->itemRental()->create([
            'price_per_day' => null,
        ]);

        $this->assertNull($service->formatted_rental_price);
    }

    public function test_service_type_immutability_does_not_block_other_updates(): void
    {
        $service = Service::factory()->itemRental()->create([
            'name' => 'Original Name',
        ]);

        $service->update(['name' => 'Updated Name', 'service_type' => ServiceType::TimeSlot]);
        $service->refresh();

        $this->assertEquals('Updated Name', $service->name);
        $this->assertEquals(ServiceType::ItemRental, $service->service_type);
    }

    /**
     * ClickUp 123k99ct3j1 — sedno zgłoszenia: a save with NO changes must
     * not mutate metadata.specs when it is already in the canonical list
     * shape. Pins the exact invariant PanelWalkthroughTest checks end-to-end
     * for every resource — this test is the narrow, Service-specific proof.
     */
    public function test_no_op_save_does_not_mutate_a_list_shaped_specs_field(): void
    {
        $specs = [['label' => 'Moc', 'value' => 800, 'unit' => 'W']];
        $service = Service::factory()->itemRental()->create(['metadata' => ['specs' => $specs]]);

        $service->refresh();
        $service->save();
        $service->refresh();

        $this->assertSameJson($specs, $service->metadata['specs']);
        $this->assertFalse($service->wasChanged());
    }

    /**
     * App\Models\Concerns\NormalizesSpecsShape — the standing defense
     * against a dict-shaped specs field reaching the database from ANY
     * write path (not only Filament's Repeater, which is what the
     * migration + fixed seeder handle for existing/seeded data).
     */
    public function test_saving_normalizes_a_dict_shaped_specs_field_into_list_shape(): void
    {
        $service = Service::factory()->itemRental()->create();

        $service->metadata = ['specs' => ['power_w' => 800, 'weight_kg' => 4.2]];
        $service->save();
        $service->refresh();

        $this->assertSameJson([
            ['label' => 'Moc', 'value' => 800, 'unit' => 'W'],
            ['label' => 'Waga', 'value' => 4.2, 'unit' => 'kg'],
        ], $service->metadata['specs']);
    }

    public function test_saving_leaves_an_empty_specs_field_untouched(): void
    {
        $service = Service::factory()->itemRental()->create(['metadata' => ['specs' => []]]);

        $service->refresh();
        $service->save();
        $service->refresh();

        $this->assertSame([], $service->metadata['specs']);
    }

    // Optional rates: "above zero or absent" ------------------------------------------------------

    /**
     * An unsaved rental with every price column pinned; 100 a day, no optional rate.
     *
     * @param  array<string, mixed>  $rates
     */
    private function rentalWithRates(array $rates = []): Service
    {
        return (new Service)->forceFill($rates + [
            'service_type' => ServiceType::ItemRental,
            'price_per_day' => 100,
            'price_per_hour' => null,
            'price_per_week' => null,
            'price_per_day_long' => null,
            'price_threshold_days' => null,
            'deposit_amount' => null,
        ]);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: ?float, 2: ?float}> */
    public static function optionalRates(): array
    {
        return [
            'nothing stored' => [[], null, null],
            'zero' => [['price_per_day_long' => 0, 'price_threshold_days' => 3, 'price_per_week' => 0], null, null],
            'the decimal string zero' => [['price_per_day_long' => '0.00', 'price_threshold_days' => 3, 'price_per_week' => '0.00'], null, null],
            'negative' => [['price_per_day_long' => -5, 'price_threshold_days' => 3, 'price_per_week' => -5], null, null],
            'the smallest rate' => [['price_per_day_long' => 0.01, 'price_threshold_days' => 3, 'price_per_week' => 0.01], 0.01, 0.01],
            'long rate without a threshold' => [['price_per_day_long' => 80], null, null],
            'long rate with a threshold of 0' => [['price_per_day_long' => 80, 'price_threshold_days' => 0], null, null],
        ];
    }

    /** @param array<string, mixed> $rates */
    #[DataProvider('optionalRates')]
    public function test_an_optional_rate_exists_only_above_zero(array $rates, ?float $long, ?float $weekly): void
    {
        $service = $this->rentalWithRates($rates);

        $this->assertSame($long, $service->longDailyRate());
        $this->assertSame($weekly, $service->weeklyRate());
    }

    /** @return array<string, array{0: array<string, mixed>, 1: int}> */
    public static function absentRatesAtDurationsThatWouldUseThem(): array
    {
        return [
            'long rate 0 past the threshold' => [['price_per_day_long' => 0, 'price_threshold_days' => 3], 5],
            'long rate negative past the threshold' => [['price_per_day_long' => -5, 'price_threshold_days' => 3], 5],
            'long rate with a negative threshold' => [['price_per_day_long' => 80, 'price_threshold_days' => -1], 5],
            'weekly rate 0 at seven days' => [['price_per_week' => 0], 7],
            'weekly rate 0 with a remainder' => [['price_per_week' => 0], 10],
            'weekly rate negative' => [['price_per_week' => -5], 10],
            'both 0' => [['price_per_day_long' => 0, 'price_threshold_days' => 3, 'price_per_week' => 0], 10],
            'both null' => [[], 10],
        ];
    }

    /** @param array<string, mixed> $rates */
    #[DataProvider('absentRatesAtDurationsThatWouldUseThem')]
    public function test_an_absent_optional_rate_never_lowers_the_price(array $rates, int $days): void
    {
        $pricing = app(RentalAvailabilityService::class)->calculatePricing($this->rentalWithRates($rates), $days, 2);

        $this->assertSame(['unit' => 'daily', 'unit_price' => 100.0, 'total' => 100.0 * $days * 2], $pricing);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: int, 2: array<string, mixed>}> */
    public static function normalRates(): array
    {
        $long = ['price_per_day_long' => 80, 'price_threshold_days' => 3];

        return [
            'daily' => [[], 3, ['unit' => 'daily', 'unit_price' => 100.0, 'total' => 600.0]],
            'below the threshold' => [$long, 2, ['unit' => 'daily', 'unit_price' => 100.0, 'total' => 400.0]],
            'from the threshold' => [$long, 3, ['unit' => 'daily', 'unit_price' => 80.0, 'total' => 480.0]],
            'a whole week' => [['price_per_week' => 500], 7, ['unit' => 'weekly', 'unit_price' => '500.00', 'total' => 1000.0]],
            'a week and two days' => [['price_per_week' => 500], 9, ['unit' => 'weekly', 'unit_price' => '500.00', 'total' => 1400.0]],
            'a week, the remainder at the long rate' => [$long + ['price_per_week' => 420], 10, ['unit' => 'weekly', 'unit_price' => '420.00', 'total' => 1320.0]],
            'a weekly rate that is no better' => [['price_per_week' => 700], 7, ['unit' => 'daily', 'unit_price' => 100.0, 'total' => 1400.0]],
        ];
    }

    /**
     * @param  array<string, mixed>  $rates
     * @param  array<string, mixed>  $expected
     */
    #[DataProvider('normalRates')]
    public function test_normal_rates_are_priced_as_before(array $rates, int $days, array $expected): void
    {
        $this->assertSame($expected, app(RentalAvailabilityService::class)->calculatePricing($this->rentalWithRates($rates), $days, 2));
    }

    public function test_formatted_rental_price_leaves_out_a_zero_weekly_rate(): void
    {
        $this->assertSame('100,00 zł/dzień', $this->rentalWithRates(['price_per_week' => 0])->formatted_rental_price);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: bool}> */
    public static function orderability(): array
    {
        return [
            'active rental with a price' => [[], true],
            'the smallest price' => [['price_per_day' => 0.01], true],
            'inactive' => [['is_active' => false], false],
            'price on request' => [['price_on_request' => true], false],
            'zero price' => [['price_per_day' => 0], false],
            'negative price' => [['price_per_day' => -1], false],
            'no price' => [['price_per_day' => null], false],
            'time slot service' => [['service_type' => ServiceType::TimeSlot], false],
            'no type' => [['service_type' => null], false],
        ];
    }

    /** @param  array<string, mixed>  $attributes */
    #[DataProvider('orderability')]
    public function test_is_orderable_online(array $attributes, bool $expected): void
    {
        $service = new Service(array_merge([
            'service_type' => ServiceType::ItemRental,
            'is_active' => true,
            'price_on_request' => false,
            'price_per_day' => 100,
        ], $attributes));

        $this->assertSame($expected, $service->isOrderableOnline());
    }
}
