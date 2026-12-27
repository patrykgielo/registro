<?php

declare(strict_types=1);

namespace Tests\Unit\Support\ContentGrid;

use App\Support\ContentGrid\ServiceGridCriteria;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The block's `query` array is read on a public page and may be anything. Whatever it holds, the
 * criteria must come out usable - never an exception, never a foreign type in SQL.
 */
class ServiceGridCriteriaTest extends TestCase
{
    public function test_an_empty_array_gives_the_defaults(): void
    {
        $criteria = ServiceGridCriteria::fromBlockData([]);

        $this->assertSame([], $criteria->categoryIds);
        $this->assertNull($criteria->priceMin);
        $this->assertNull($criteria->priceMax);
        $this->assertFalse($criteria->onlyNew);
        $this->assertSame(30, $criteria->newDays);
        $this->assertFalse($criteria->onlyPromo);
        $this->assertFalse($criteria->onlyFeatured);
        $this->assertFalse($criteria->onlyInStock);
        $this->assertSame('manual', $criteria->sort);
        $this->assertSame(6, $criteria->limit);
        $this->assertNull($criteria->seeAllUrl);
        $this->assertNull($criteria->seeAllLabel);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function garbage(): array
    {
        return [
            'string' => ['nonsense'],
            'null' => [null],
            'int' => [42],
            'list of numbers' => [[1, 2, 3]],
            'bool' => [true],
        ];
    }

    #[DataProvider('garbage')]
    public function test_data_that_is_not_a_key_value_map_gives_the_defaults(mixed $data): void
    {
        $criteria = ServiceGridCriteria::fromBlockData($data);

        $this->assertEquals(ServiceGridCriteria::fromBlockData([]), $criteria);
    }

    public function test_every_field_is_read(): void
    {
        $criteria = ServiceGridCriteria::fromBlockData([
            'category_ids' => [3, '4'],
            'price_min' => '10',
            'price_max' => 99.5,
            'only_new' => true,
            'new_days' => '14',
            'only_promo' => true,
            'only_featured' => true,
            'only_in_stock' => true,
            'sort' => 'popular',
            'limit' => 12,
            'see_all_url' => '/wypozyczalnia',
            'see_all_label' => '  Cały katalog  ',
        ]);

        $this->assertSame([3, 4], $criteria->categoryIds);
        $this->assertSame(10.0, $criteria->priceMin);
        $this->assertSame(99.5, $criteria->priceMax);
        $this->assertTrue($criteria->onlyNew);
        $this->assertSame(14, $criteria->newDays);
        $this->assertTrue($criteria->onlyPromo);
        $this->assertTrue($criteria->onlyFeatured);
        $this->assertTrue($criteria->onlyInStock);
        $this->assertSame('popular', $criteria->sort);
        $this->assertSame(12, $criteria->limit);
        $this->assertSame('/wypozyczalnia', $criteria->seeAllUrl);
        $this->assertSame('Cały katalog', $criteria->seeAllLabel);
    }

    public function test_category_ids_are_cast_deduplicated_and_capped(): void
    {
        $criteria = ServiceGridCriteria::fromBlockData([
            'category_ids' => [1, '1', 'x', -2, 0, 3.5, null, [4], '7'],
        ]);

        $this->assertSame([1, 7], $criteria->categoryIds);

        $many = ServiceGridCriteria::fromBlockData(['category_ids' => range(1, 500)]);
        $this->assertCount(ServiceGridCriteria::MAX_CATEGORY_IDS, $many->categoryIds);

        $this->assertSame([], ServiceGridCriteria::fromBlockData(['category_ids' => 'abc'])->categoryIds);
    }

    public function test_price_bounds_accept_numbers_and_comma_decimals_and_reject_the_rest(): void
    {
        $criteria = ServiceGridCriteria::fromBlockData(['price_min' => '12,5', 'price_max' => '40']);
        $this->assertSame(12.5, $criteria->priceMin);
        $this->assertSame(40.0, $criteria->priceMax);

        foreach (['', null, 'abc', -5, true, [], 'INF', 'NaN'] as $bad) {
            $criteria = ServiceGridCriteria::fromBlockData(['price_min' => $bad, 'price_max' => $bad]);
            $this->assertNull($criteria->priceMin, 'min from '.var_export($bad, true));
            $this->assertNull($criteria->priceMax, 'max from '.var_export($bad, true));
        }

        $this->assertSame(0.0, ServiceGridCriteria::fromBlockData(['price_min' => 0])->priceMin, 'zero is a legal bound');
    }

    public function test_min_greater_than_max_drops_both_bounds_and_says_so(): void
    {
        $criteria = ServiceGridCriteria::fromBlockData(['price_min' => 200, 'price_max' => 100]);

        $this->assertNull($criteria->priceMin);
        $this->assertNull($criteria->priceMax);
        $this->assertTrue($criteria->priceRangeInvalid);
        $this->assertFalse($criteria->hasPriceBound());

        $equal = ServiceGridCriteria::fromBlockData(['price_min' => 100, 'price_max' => 100]);
        $this->assertSame(100.0, $equal->priceMin);
        $this->assertFalse($equal->priceRangeInvalid);
    }

    public function test_limit_is_clamped_and_falls_back_for_foreign_types(): void
    {
        $this->assertSame(24, ServiceGridCriteria::fromBlockData(['limit' => 1000])->limit);
        $this->assertSame(24, ServiceGridCriteria::fromBlockData(['limit' => 25])->limit);
        $this->assertSame(1, ServiceGridCriteria::fromBlockData(['limit' => 0])->limit);
        $this->assertSame(1, ServiceGridCriteria::fromBlockData(['limit' => -5])->limit);
        $this->assertSame(8, ServiceGridCriteria::fromBlockData(['limit' => '8'])->limit);
        $this->assertSame(6, ServiceGridCriteria::fromBlockData(['limit' => 'many'])->limit);
        $this->assertSame(6, ServiceGridCriteria::fromBlockData(['limit' => [3]])->limit);
        $this->assertSame(6, ServiceGridCriteria::fromBlockData(['limit' => 3.7])->limit);
    }

    public function test_new_days_is_clamped_between_one_and_a_year(): void
    {
        $this->assertSame(365, ServiceGridCriteria::fromBlockData(['new_days' => 9999])->newDays);
        $this->assertSame(1, ServiceGridCriteria::fromBlockData(['new_days' => 0])->newDays);
        $this->assertSame(30, ServiceGridCriteria::fromBlockData(['new_days' => 'x'])->newDays);
    }

    public function test_an_unknown_sort_means_manual(): void
    {
        $this->assertSame('manual', ServiceGridCriteria::fromBlockData(['sort' => 'random; DROP TABLE'])->sort);
        $this->assertSame('manual', ServiceGridCriteria::fromBlockData(['sort' => ['popular']])->sort);

        foreach (ServiceGridCriteria::SORTS as $sort) {
            $this->assertSame($sort, ServiceGridCriteria::fromBlockData(['sort' => $sort])->sort);
        }
    }

    public function test_flags_only_turn_on_for_real_truthy_values(): void
    {
        foreach ([true, 1, '1', 'true'] as $on) {
            $this->assertTrue(ServiceGridCriteria::fromBlockData(['only_new' => $on])->onlyNew);
        }
        foreach ([false, 0, '0', '', null, 'yes', [], [1]] as $off) {
            $this->assertFalse(ServiceGridCriteria::fromBlockData(['only_new' => $off])->onlyNew);
        }
    }

    public function test_an_unsafe_see_all_link_is_dropped_and_the_label_is_trimmed_and_capped(): void
    {
        $this->assertNull(ServiceGridCriteria::fromBlockData(['see_all_url' => 'javascript:alert(1)'])->seeAllUrl);
        $this->assertNull(ServiceGridCriteria::fromBlockData(['see_all_url' => '//evil.example'])->seeAllUrl);
        $this->assertNull(ServiceGridCriteria::fromBlockData(['see_all_url' => ['x']])->seeAllUrl);
        $this->assertNull(ServiceGridCriteria::fromBlockData(['see_all_url' => '   '])->seeAllUrl);
        $this->assertSame('https://example.com/a', ServiceGridCriteria::fromBlockData(['see_all_url' => ' https://example.com/a '])->seeAllUrl);

        $long = ServiceGridCriteria::fromBlockData(['see_all_label' => str_repeat('ż', 200)]);
        $this->assertSame(ServiceGridCriteria::MAX_LABEL_LENGTH, mb_strlen((string) $long->seeAllLabel));
        $this->assertNull(ServiceGridCriteria::fromBlockData(['see_all_label' => ['x']])->seeAllLabel);
    }

    public function test_the_hash_changes_with_the_criteria(): void
    {
        $a = ServiceGridCriteria::fromBlockData(['only_new' => true]);
        $b = ServiceGridCriteria::fromBlockData(['only_new' => true, 'limit' => 7]);

        $this->assertSame($a->hash(), ServiceGridCriteria::fromBlockData(['only_new' => true])->hash());
        $this->assertNotSame($a->hash(), $b->hash());
    }
}
