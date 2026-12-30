<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\InquiryStatus;
use App\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Inquiry>
 */
class InquiryFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'service_name' => 'Zagęszczarka',
            'name' => fake()->name(),
            'email' => fake()->safeEmail(),
            'phone' => fake()->numerify('+48 ### ### ###'),
            'message' => fake()->sentence(),
            'status' => InquiryStatus::New,
        ];
    }

    public function inProgress(): static
    {
        return $this->state(fn (): array => [
            'status' => InquiryStatus::InProgress,
            'first_status_change_at' => now(),
        ]);
    }

    public function closed(?\DateTimeInterface $at = null): static
    {
        return $this->state(fn (): array => [
            'status' => InquiryStatus::Closed,
            'first_status_change_at' => $at ?? now(),
            'closed_at' => $at ?? now(),
        ]);
    }
}
