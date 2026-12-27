<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\Service;
use Tests\TestCase;

/**
 * `metadata.specs[].highlight` is stored as `true` or not at all - the product tile trusts "key present = starred".
 */
class ServiceSpecHighlightNormalizationTest extends TestCase
{
    public function test_the_model_hook_keeps_a_true_highlight_and_drops_every_other_value(): void
    {
        $normalised = Service::normalizeSpecHighlights([
            ['label' => 'A', 'value' => '1', 'unit' => null, 'highlight' => true],
            ['label' => 'B', 'value' => '2', 'unit' => null, 'highlight' => false],
            ['label' => 'C', 'value' => '3', 'unit' => null, 'highlight' => null],
            ['label' => 'D', 'value' => '4', 'unit' => null, 'highlight' => '1'],
            ['label' => 'E', 'value' => '5', 'unit' => null],
        ]);

        $this->assertSame([
            ['label' => 'A', 'value' => '1', 'unit' => null, 'highlight' => true],
            ['label' => 'B', 'value' => '2', 'unit' => null],
            ['label' => 'C', 'value' => '3', 'unit' => null],
            ['label' => 'D', 'value' => '4', 'unit' => null, 'highlight' => true],
            ['label' => 'E', 'value' => '5', 'unit' => null],
        ], $normalised);
    }
}
