<?php

namespace Database\Factories;

use App\Enums\ServiceType;
use App\Models\Organization;
use App\Models\RentalCategory;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Service>
 */
class ServiceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->words(3, true),
            'description' => fake()->optional(0.7)->sentence(),
            'service_type' => ServiceType::TimeSlot,
            'duration_minutes' => fake()->randomElement([60, 120, 180, 240, 360, 480]),
            'price' => fake()->randomFloat(2, 100, 1500),
            'is_active' => true,
            'sort_order' => fake()->numberBetween(0, 100),
        ];
    }

    public function itemRental(): static
    {
        $name = fake()->words(3, true).' '.fake()->numberBetween(100, 999);

        $pricePerDay = fake()->randomFloat(2, 50, 500);

        return $this->state(fn (array $attributes) => [
            'service_type' => ServiceType::ItemRental,
            'organization_id' => Organization::factory(),
            // The category belongs to the SAME organization as the item (the model forbids anything
            // else on update). A category of a brand-new organization made the product page 404
            // once its address started to contain the category (offer phase 3: category-scoped binding).
            'rental_category_id' => fn (array $attributes) => RentalCategory::factory()->state(['organization_id' => $attributes['organization_id']]),
            'name' => $name,
            'slug' => Str::slug($name),
            'quantity_total' => fake()->numberBetween(1, 10),
            'price' => $pricePerDay,
            'price_per_day' => $pricePerDay,
            'price_per_hour' => fake()->optional(0.3)->randomFloat(2, 10, 100),
            'price_per_week' => fake()->optional(0.5)->randomFloat(2, $pricePerDay * 5, $pricePerDay * 7),
            'deposit_amount' => fake()->optional(0.5)->randomFloat(2, 100, 2000),
            'duration_minutes' => 0,
        ]);
    }
}
