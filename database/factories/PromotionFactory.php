<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\PageLayout;
use App\Models\Organization;
use App\Models\Promotion;
use App\Models\Service;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Promotion>
 */
class PromotionFactory extends Factory
{
    protected $model = Promotion::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'title' => 'Promocja '.fake()->unique()->numberBetween(1, 999999),
            'slug' => 'promocja-'.fake()->unique()->numberBetween(1, 999999),
            'body' => '<p>'.fake()->sentence().'</p>',
            'layout' => PageLayout::DEFAULT,
            'active' => true,
            'valid_from' => null,
            'valid_until' => null,
        ];
    }

    /**
     * Switched on and inside its window (no start / end limits).
     */
    public function active(): static
    {
        return $this->state(fn () => [
            'active' => true,
            'valid_from' => now()->subDay(),
            'valid_until' => now()->addMonth(),
        ]);
    }

    public function inactive(): static
    {
        return $this->state(fn () => ['active' => false]);
    }

    /**
     * Switched on, but the window is over.
     */
    public function expired(): static
    {
        return $this->state(fn () => [
            'active' => true,
            'valid_from' => now()->subMonths(2),
            'valid_until' => now()->subDay(),
        ]);
    }

    /**
     * Switched on, but the window has not started yet.
     */
    public function upcoming(): static
    {
        return $this->state(fn () => [
            'active' => true,
            'valid_from' => now()->addWeek(),
            'valid_until' => now()->addMonths(2),
        ]);
    }

    /**
     * Attach products after creation. No tenant check here on purpose: a test that needs a
     * cross-tenant link builds it explicitly (raw insert) and says so.
     */
    public function forServices(Service ...$services): static
    {
        return $this->afterCreating(function (Promotion $promotion) use ($services): void {
            $promotion->services()->syncWithoutDetaching(array_map(fn (Service $s) => $s->id, $services));
        });
    }
}
