<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\MenuLocation;
use App\Models\MenuItem;
use App\Models\Organization;
use App\Support\Cms\LinkRef;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MenuItem>
 */
class MenuItemFactory extends Factory
{
    protected $model = MenuItem::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'location' => MenuLocation::HEADER,
            'label' => 'Pozycja '.fake()->unique()->numberBetween(1, 999999),
            'url' => 'https://example.com/'.fake()->unique()->numberBetween(1, 999999),
            'url_ref' => null,
            'sort' => 0,
            'is_active' => true,
        ];
    }

    public function header(): static
    {
        return $this->state(['location' => MenuLocation::HEADER]);
    }

    public function footer(): static
    {
        return $this->state(['location' => MenuLocation::FOOTER]);
    }

    public function both(): static
    {
        return $this->state(['location' => MenuLocation::BOTH]);
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }

    public function external(string $url = 'https://example.com/zewnetrzna'): static
    {
        return $this->state(['url' => $url, 'url_ref' => null]);
    }

    public function pointingAt(LinkRef $ref, ?string $cachedPath = null): static
    {
        return $this->state(['url' => $cachedPath, 'url_ref' => $ref->toArray()]);
    }
}
