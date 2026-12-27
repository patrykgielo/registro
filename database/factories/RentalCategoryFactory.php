<?php

namespace Database\Factories;

use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\RentalCategory>
 */
class RentalCategoryFactory extends Factory
{
    private const NAMES = [
        'Elektronarzędzia',
        'Maszyny budowlane',
        'Sprzęt ogrodniczy',
        'Rusztowania',
        'Agregaty prądotwórcze',
        'Narzędzia ręczne',
        'Sprzęt spawalniczy',
        'Kompresory',
    ];

    public function definition(): array
    {
        $name = $this->distinctName();

        return [
            'organization_id' => Organization::factory(),
            'name' => $name,
            // The suffix: an organization may already hold the plain slug (typed by a test, written by the
            // catalogue import), and (organization_id, slug) is unique.
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(8)),
            'description' => fake()->optional()->sentence(),
            'icon' => fake()->optional()->randomElement(['wrench-screwdriver', 'cube', 'cog-6-tooth']),
            'sort_order' => fake()->numberBetween(0, 10),
            'is_active' => true,
        ];
    }

    /** Distinct names while the list lasts (tests tell categories apart by name), then suffixed ones. */
    private function distinctName(): string
    {
        try {
            return fake()->unique()->randomElement(self::NAMES);
        } catch (\OverflowException) {
            return fake()->randomElement(self::NAMES).' '.Str::random(6);
        }
    }

    public function inactive(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_active' => false,
        ]);
    }
}
