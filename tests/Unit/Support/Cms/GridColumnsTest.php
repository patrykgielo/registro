<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Cms;

use App\Support\Cms\GridColumns;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Filament stores a Select's option key as saved by PHP's array handling: '4' becomes int 4. A view that
 * compares against strings drops that value into its default. normalize() is the one place that decides.
 */
class GridColumnsTest extends TestCase
{
    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function values(): array
    {
        return [
            'string 2' => ['2', '2'],
            'int 2' => [2, '2'],
            'string 3' => ['3', '3'],
            'int 3' => [3, '3'],
            'string 4' => ['4', '4'],
            'int 4 (what the panel really stores)' => [4, '4'],
            'null (block older than the field)' => [null, '3'],
            'empty string' => ['', '3'],
            'out of range string' => ['7', '3'],
            'out of range int' => [7, '3'],
            'zero' => [0, '3'],
            'empty array' => [[], '3'],
            'array holding a valid value' => [['4'], '3'],
            'trailing whitespace' => ['3 ', '3'],
            'padded valid value' => [' 4 ', '4'],
            'garbage' => ['abc', '3'],
            'bool true' => [true, '3'],
            'float' => [4.0, '3'],
        ];
    }

    #[DataProvider('values')]
    public function test_it_normalizes_any_stored_shape_to_one_of_three_strings(mixed $stored, string $expected): void
    {
        $this->assertSame($expected, GridColumns::normalize($stored));
    }
}
