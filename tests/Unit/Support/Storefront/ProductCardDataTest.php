<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Storefront;

use App\Enums\ProductCardStyle;
use App\Enums\ServiceType;
use App\Models\Service;
use App\Services\RentalAvailabilityService;
use App\Support\Storefront\ProductCardData;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * What one product tile prints (name split, parameter rows, prices), for unsaved models: nothing here
 * needs the database. Query count: Tests\Feature\Storefront\ProductCardDataQueryTest.
 */
class ProductCardDataTest extends TestCase
{
    private const NBSP = "\u{00A0}";

    /** @param  array<string, mixed>  $attributes */
    private function service(ServiceType $type, array $attributes = []): Service
    {
        return (new Service)->forceFill($attributes + ['service_type' => $type, 'name' => 'Produkt', 'slug' => 'produkt']);
    }

    /** @param  array<string, mixed>  $attributes */
    private function rental(array $attributes = []): Service
    {
        return $this->service(ServiceType::ItemRental, $attributes);
    }

    /** @param  array<string, mixed>  $attributes */
    private function slot(array $attributes = []): Service
    {
        return $this->service(ServiceType::TimeSlot, $attributes);
    }

    private function card(Service $service, ProductCardStyle $style = ProductCardStyle::Soft): ProductCardData
    {
        return ProductCardData::fromService($service, $style);
    }

    /** @return array<int, string> */
    private function texts(Service $service, ProductCardStyle $style = ProductCardStyle::Soft): array
    {
        return array_map(
            fn (array $row): string => $row['label'] === null ? $row['value'] : "{$row['label']}={$row['value']}",
            $this->card($service, $style)->rows,
        );
    }

    /** @return array<string, mixed> */
    private function spec(string $label, mixed $value, ?string $unit = null, mixed $highlight = null): array
    {
        return ['label' => $label, 'value' => $value, 'unit' => $unit] + ($highlight === null ? [] : ['highlight' => $highlight]);
    }

    /** @return array<string, mixed> six specs, none starred */
    private function sixSpecs(): array
    {
        return ['specs' => array_map(fn (int $n): array => $this->spec("P{$n}", "{$n}"), range(1, 6))];
    }

    // Rows -----------------------------------------------------------------------------------------

    public function test_starred_specs_come_first_with_their_unit_then_the_features(): void
    {
        $rental = $this->rental([
            'metadata' => ['specs' => [
                $this->spec('Moc', 800, 'W', true),
                $this->spec('Waga', '2,4', 'kg'),
                $this->spec('Obroty', 0, '', true),
            ]],
            'features' => ['Walizka w komplecie'],
        ]);

        $this->assertSame([
            ['label' => 'Moc', 'value' => '800'.self::NBSP.'W'],
            ['label' => 'Obroty', 'value' => '0'],
            ['label' => null, 'value' => 'Walizka w komplecie'],
        ], $this->card($rental)->rows);
    }

    public function test_only_a_real_true_counts_as_starred_and_a_star_needs_label_and_value(): void
    {
        $rental = $this->rental([
            'metadata' => ['specs' => [
                $this->spec('A', '1', null, 'true'),
                $this->spec('B', '2', null, 1),
                $this->spec('C', '', 'W', true),
                $this->spec('', '800', 'W', true),
                $this->spec('D', '4', null, true),
            ]],
        ]);

        $this->assertSame(['D=4'], $this->texts($rental));
    }

    public function test_at_most_four_rows(): void
    {
        $starred = ['specs' => array_map(fn (int $n): array => $this->spec("S{$n}", "{$n}", null, true), range(1, 3))];

        $this->assertSame(['S1=1', 'S2=2', 'S3=3', 'f1'], $this->texts($this->rental(['metadata' => $starred, 'features' => ['f1', 'f2']])));
        $this->assertSame(4, Service::TILE_POINTS_LIMIT);

        $six = ['specs' => array_map(fn (int $n): array => $this->spec("S{$n}", "{$n}", null, true), range(1, 6))];
        $this->assertCount(4, $this->card($this->rental(['metadata' => $six]))->rows);
    }

    public function test_a_feature_repeating_the_label_of_a_filled_spec_is_skipped_starred_or_not(): void
    {
        $rental = $this->rental([
            'metadata' => ['specs' => [
                $this->spec('Moc', 800, 'W', true),
                $this->spec('Masa  robocza', '90', 'kg'),
                $this->spec('Szerokość', ''),
            ]],
            'features' => ['moc: 900 W', 'MASA ROBOCZA : 1 t', 'Szerokość: 50 cm', 'Zasięg: 5 m', 'Moc bez dwukropka'],
        ]);

        $this->assertSame(['Moc=800'.self::NBSP.'W', 'Szerokość=50 cm', 'Zasięg=5 m', 'Moc bez dwukropka'], $this->texts($rental));
    }

    public function test_a_number_and_its_short_unit_do_not_break_apart(): void
    {
        $rental = $this->rental(['metadata' => ['specs' => [
            $this->spec('Wydajność', '40', 'l/min', true),
            $this->spec('Ciśnienie', '7', '12345678', true),
            $this->spec('Zużycie', '2', 'litra na godzinę pracy', true),
            $this->spec('Klasa', 'A', '', true),
        ]]]);

        $this->assertSame(
            ['40'.self::NBSP.'l/min', '7'.self::NBSP.'12345678', '2 litra na godzinę pracy', 'A'],
            array_column($this->card($rental)->rows, 'value'),
        );
    }

    public function test_a_feature_splits_only_at_the_first_colon_followed_by_a_space(): void
    {
        $rental = $this->rental(['features' => ['Uwaga: napięcie: 230 V', 'Czynne 8:00-16:00', 'Koniec: ', ': początek']]);

        $this->assertSame([
            ['label' => 'Uwaga', 'value' => 'napięcie: 230 V'],
            ['label' => null, 'value' => 'Czynne 8:00-16:00'],
            ['label' => null, 'value' => 'Koniec:'],
            ['label' => null, 'value' => ': początek'],
        ], $this->card($rental)->rows);
    }

    public function test_blank_and_non_text_features_are_skipped(): void
    {
        $rental = $this->rental(['features' => ['', '   ', null, ['tablica'], 'Dobra']]);

        $this->assertSame(['Dobra'], $this->texts($rental));
    }

    #[DataProvider('parameterCounts')]
    public function test_with_nothing_chosen_the_first_specs_are_shown_per_style(ProductCardStyle $style, int $count): void
    {
        $rows = $this->card($this->rental(['metadata' => $this->sixSpecs()]), $style)->rows;

        $this->assertSame(array_slice(['1', '2', '3'], 0, $count), array_column($rows, 'value'));
        $this->assertSame($count, $style->defaultParameterCount());
    }

    /** @return array<string, array{ProductCardStyle, int}> */
    public static function parameterCounts(): array
    {
        return [
            'soft' => [ProductCardStyle::Soft, 2],
            'catalog' => [ProductCardStyle::Catalog, 2],
            'technical' => [ProductCardStyle::Technical, 3],
            'industrial' => [ProductCardStyle::Industrial, 3],
        ];
    }

    public function test_features_alone_replace_the_default_specs_but_repeating_ones_do_not(): void
    {
        $this->assertSame(['Walizka'], $this->texts($this->rental(['metadata' => $this->sixSpecs(), 'features' => ['Walizka']])));
        $this->assertSame(['P1=1', 'P2=2'], $this->texts($this->rental(['metadata' => $this->sixSpecs(), 'features' => ['P3: x']])));
    }

    public function test_default_specs_skip_rows_without_a_value(): void
    {
        $rental = $this->rental(['metadata' => ['specs' => [$this->spec('A', ''), $this->spec('B', '2'), 'x', $this->spec('C', '3'), $this->spec('D', '4')]]]);

        $this->assertSame(['B=2', 'C=3'], $this->texts($rental));
    }

    public function test_a_time_slot_shows_its_duration_first_then_features_and_no_specs(): void
    {
        $slot = $this->slot([
            'duration_minutes' => 90,
            'features' => ['Mycie', 'Woskowanie', 'Odkurzanie', 'Szyby'],
            'metadata' => ['specs' => [$this->spec('Moc', 800, 'W', true)]],
        ]);

        $this->assertSame(['Czas trwania=1 godz, 30 min', 'Mycie', 'Woskowanie', 'Odkurzanie'], $this->texts($slot));
        $this->assertSame([], $this->texts($this->slot(['duration_minutes' => null, 'metadata' => ['specs' => [$this->spec('Moc', 8)]]])));
        $this->assertSame([], $this->texts($this->slot(['duration_minutes' => 0])));
    }

    public function test_malformed_data_gives_no_rows_instead_of_an_error(): void
    {
        $this->assertSame([], $this->texts($this->rental(['metadata' => ['specs' => 'x'], 'features' => 'y'])));
        $this->assertSame([], $this->texts($this->rental()));
    }

    // Excerpt --------------------------------------------------------------------------------------

    public function test_the_excerpt_is_used_only_when_there_are_no_rows(): void
    {
        $this->assertSame('Krótko', $this->card($this->rental(['excerpt' => ' Krótko ']))->excerpt);
        $this->assertNull($this->card($this->rental(['excerpt' => 'Krótko', 'features' => ['a']]))->excerpt);
        $this->assertNull($this->card($this->rental())->excerpt);
    }

    public function test_without_an_excerpt_the_description_is_stripped_and_cut(): void
    {
        $rental = $this->rental(['description' => '<p>Młot &amp; wiertarka</p><p>w jednym '.str_repeat('a', 200).'</p>']);
        $excerpt = (string) $this->card($rental)->excerpt;

        $this->assertStringStartsWith('Młot & wiertarka w jednym aaa', $excerpt);
        $this->assertStringEndsWith('...', $excerpt);
        $this->assertLessThanOrEqual(103, mb_strlen($excerpt));
        $this->assertNull($this->card($this->rental(['description' => '<p> </p>']))->excerpt);
    }

    // Deposit --------------------------------------------------------------------------------------

    public function test_only_the_technical_style_adds_the_deposit_as_the_last_row_beyond_the_limit(): void
    {
        $rental = $this->rental(['deposit_amount' => 1500, 'features' => ['a', 'b', 'c', 'd', 'e']]);
        $rows = $this->card($rental, ProductCardStyle::Technical)->rows;

        $this->assertCount(5, $rows);
        $this->assertSame(['label' => 'Kaucja', 'value' => '1'.self::NBSP.'500'.self::NBSP.'zł'], end($rows));

        foreach ([ProductCardStyle::Soft, ProductCardStyle::Catalog, ProductCardStyle::Industrial] as $style) {
            $this->assertNotContains('Kaucja', array_column($this->card($rental, $style)->rows, 'label'), $style->value);
        }
    }

    public function test_there_is_no_deposit_row_without_a_deposit_for_a_service_or_on_request(): void
    {
        $technical = ProductCardStyle::Technical;

        $this->assertSame([], $this->card($this->rental(['deposit_amount' => 0]), $technical)->rows);
        $this->assertSame([], $this->card($this->slot(['deposit_amount' => 100]), $technical)->rows);
        $this->assertSame([], $this->card($this->rental(['deposit_amount' => 100, 'price_on_request' => true]), $technical)->rows);
    }

    public function test_the_deposit_alone_does_not_hide_the_excerpt(): void
    {
        $card = $this->card($this->rental(['deposit_amount' => 100, 'excerpt' => 'Opis']), ProductCardStyle::Technical);

        $this->assertSame('Opis', $card->excerpt);
        $this->assertCount(1, $card->rows);
    }

    // Name -----------------------------------------------------------------------------------------

    /** @param  array{?string, string}  $expected */
    #[DataProvider('names')]
    public function test_the_name_splits_into_kind_and_model_at_the_brand(string $name, ?string $brand, array $expected): void
    {
        $card = $this->card($this->rental(['name' => $name, 'brand' => $brand]));

        $this->assertSame($expected, [$card->kind, $card->model]);
    }

    /** @return array<string, array{string, ?string, array{?string, string}}> */
    public static function names(): array
    {
        $kind36 = str_repeat('ż', 36);
        $model45 = 'Bosch '.str_repeat('ó', 39);

        return [
            'kind and model' => ['Młot wyburzeniowy Bosch GSH 11', 'Bosch', ['Młot wyburzeniowy', 'Bosch GSH 11']],
            'brand in another case' => ['Nagrzewnica MASTER B 30', 'Master', ['Nagrzewnica', 'MASTER B 30']],
            'polish brand in another case' => ['Młot ŁUCZNIK 5', 'Łucznik', ['Młot', 'ŁUCZNIK 5']],
            'separator before the brand' => ['Agregat – Honda EU 22i', 'Honda', ['Agregat', 'Honda EU 22i']],
            'brand with regex characters' => ['Pompa A+B (2) model', 'A+B (2)', ['Pompa', 'A+B (2) model']],
            'no brand' => ['Młot Bosch', null, [null, 'Młot Bosch']],
            'empty brand' => ['Młot Bosch', '  ', [null, 'Młot Bosch']],
            'brand not in the name' => ['Młot GSH 11', 'Bosch', [null, 'Młot GSH 11']],
            'brand only inside a word' => ['Młot Boschman 11', 'Bosch', [null, 'Młot Boschman 11']],
            'name starts with the brand' => ['Bosch GSH 11', 'Bosch', [null, 'Bosch GSH 11']],
            'kind of exactly 36' => ["{$kind36} Bosch X", 'Bosch', [$kind36, 'Bosch X']],
            'kind of 37' => ["{$kind36}ż Bosch X", 'Bosch', [null, "{$kind36}ż Bosch X"]],
            'model of exactly 45' => ["Młot {$model45}", 'Bosch', ['Młot', $model45]],
            'model of 46' => ["Młot {$model45}ó", 'Bosch', [null, "Młot {$model45}ó"]],
        ];
    }

    public function test_a_time_slot_name_is_never_split(): void
    {
        $card = $this->card($this->slot(['name' => 'Mycie Karcher premium', 'brand' => 'Karcher']));

        $this->assertNull($card->kind);
        $this->assertSame('Mycie Karcher premium', $card->model);
    }

    // Price ----------------------------------------------------------------------------------------

    public function test_a_rental_price_is_gross_per_day_in_polish_number_style(): void
    {
        $card = $this->card($this->rental(['price_per_day' => 130]));
        $this->assertSame('130'.self::NBSP.'zł', $card->priceAmount);
        $this->assertSame('brutto / doba', $card->priceUnit);
        $this->assertNull($card->pricePrefix);
        $this->assertFalse($card->onRequest);

        $this->assertSame('1'.self::NBSP.'234,50'.self::NBSP.'zł', $this->card($this->rental(['price_per_day' => 1234.5]))->priceAmount);
    }

    public function test_a_service_price_takes_price_from_with_a_prefix_else_the_price(): void
    {
        $from = $this->card($this->slot(['price_from' => 200, 'price' => 300]));
        $this->assertSame(['200'.self::NBSP.'zł', 'od', null], [$from->priceAmount, $from->pricePrefix, $from->priceUnit]);

        $plain = $this->card($this->slot(['price_from' => 0, 'price' => 300]));
        $this->assertSame(['300'.self::NBSP.'zł', null, null], [$plain->priceAmount, $plain->pricePrefix, $plain->priceUnit]);
    }

    public function test_on_request_hides_every_amount(): void
    {
        foreach ([ServiceType::ItemRental, ServiceType::TimeSlot] as $type) {
            $card = $this->card($this->service($type, [
                'price_on_request' => true,
                'price_per_day' => 100, 'price_per_day_long' => 50, 'price_threshold_days' => 3,
                'price_from' => 200, 'price' => 300,
            ]));

            $this->assertTrue($card->onRequest);
            $this->assertNull($card->priceAmount);
            $this->assertNull($card->priceUnit);
            $this->assertNull($card->pricePrefix);
            $this->assertNull($card->longRate);
        }
    }

    public function test_a_missing_or_zero_price_is_no_price_and_not_on_request(): void
    {
        foreach ([$this->rental(), $this->rental(['price_per_day' => 0]), $this->slot(['price' => 0]), $this->rental(['price' => 90])] as $service) {
            $card = $this->card($service);

            $this->assertNull($card->priceAmount);
            $this->assertNull($card->priceUnit);
            $this->assertNull($card->pricePrefix);
            $this->assertFalse($card->onRequest);
        }
    }

    public function test_the_long_rate_needs_a_lower_positive_rate_and_a_threshold(): void
    {
        $rate = fn (array $attributes): ?array => $this->card($this->rental($attributes + [
            'price_per_day' => 130, 'price_per_day_long' => 56, 'price_threshold_days' => 14,
        ]))->longRate;

        $this->assertSame(['prefix' => 'od 14 dni:', 'amount' => '56'.self::NBSP.'zł', 'suffix' => '/ doba'], $rate([]));
        $this->assertNull($rate(['price_per_day_long' => 130]), 'equal is not lower');
        $this->assertNull($rate(['price_per_day_long' => 140]));
        $this->assertNull($rate(['price_per_day_long' => 0]));
        $this->assertNull($rate(['price_per_day_long' => null]));
        $this->assertNull($rate(['price_threshold_days' => 0]));
        $this->assertNull($rate(['price_threshold_days' => null]));
        $this->assertNull($rate(['price_per_day' => null]));
        $this->assertNull($this->card($this->slot(['price_per_day' => 130, 'price_per_day_long' => 56, 'price_threshold_days' => 14]))->longRate);
    }

    public function test_the_long_rate_prefix_is_declined_in_both_languages(): void
    {
        $prefix = fn (int $days): string => $this->card($this->rental([
            'price_per_day' => 130, 'price_per_day_long' => 56, 'price_threshold_days' => $days,
        ]))->longRate['prefix'];

        $this->assertSame(['od 2 dni:', 'od 14 dni:', 'od 22 dni:'], [$prefix(2), $prefix(14), $prefix(22)]);

        app()->setLocale('en');
        $this->assertSame(['from 2 days:', 'from 14 days:'], [$prefix(2), $prefix(14)]);
    }

    public function test_with_a_threshold_of_one_day_the_long_rate_is_the_price(): void
    {
        $service = fn (array $attributes): Service => $this->rental($attributes + [
            'price_per_day' => 130, 'price_per_day_long' => 56, 'price_threshold_days' => 1,
        ]);

        $card = $this->card($service([]));
        $this->assertSame('56'.self::NBSP.'zł', $card->priceAmount);
        $this->assertNull($card->longRate);
        $this->assertSame(56.0, app(RentalAvailabilityService::class)->calculatePricing($service([]), 1, 1)['total'], 'the card shows what one day costs');

        foreach ([['price_threshold_days' => 2], ['price_threshold_days' => 0], ['price_threshold_days' => null], ['price_per_day_long' => 140], ['price_per_day_long' => 0], ['price_per_day_long' => -5], ['price_threshold_days' => -1], ['price_per_day_long' => null]] as $attributes) {
            $this->assertSame('130'.self::NBSP.'zł', $this->card($service($attributes))->priceAmount, json_encode($attributes));
        }
    }

    // Link, photo, badge ---------------------------------------------------------------------------

    public function test_the_url_is_the_public_address(): void
    {
        $rental = $this->rental(['slug' => 'mlot']);

        $this->assertSame($rental->publicUrl(), $this->card($rental)->url);
        $this->assertStringEndsWith('/wypozyczalnia/produkt/mlot', $this->card($rental)->url);
    }

    public function test_the_photo_and_its_cutout_flag(): void
    {
        $none = $this->card($this->rental(['featured_image_is_cutout' => true]));
        $this->assertNull($none->photoUrl);
        $this->assertFalse($none->photoIsCutout);

        $cutout = $this->card($this->rental(['featured_image' => 'services/featured/a.jpg', 'featured_image_is_cutout' => true]));
        $this->assertSame(asset('storage/services/featured/a.jpg'), $cutout->photoUrl);
        $this->assertTrue($cutout->photoIsCutout);

        foreach ([false, null] as $flag) {
            $this->assertFalse($this->card($this->rental(['featured_image' => 'a.jpg', 'featured_image_is_cutout' => $flag]))->photoIsCutout);
        }
    }

    public function test_the_featured_flag_is_the_sellers_pick(): void
    {
        $this->assertTrue($this->card($this->rental(['is_popular' => true]))->isFeatured);
        $this->assertFalse($this->card($this->rental())->isFeatured);
    }
}
