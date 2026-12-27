<?php

declare(strict_types=1);

namespace Tests\Feature\Rental;

use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\User;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Testing\TestResponse;

/** A rental tenant reached through its real Host header (real ResolveTenant), with one category. */
trait CategoryPageTestHelpers
{
    private const HOST = 'http://kat.registro.local';

    protected Organization $org;

    protected RentalCategory $category;

    protected function setUpCategoryPage(): void
    {
        config(['app.domain' => 'registro.local']);
        $this->withoutMiddleware([ThrottleRequests::class]);

        $this->org = Organization::factory()->equipmentRental()->create(['slug' => 'kat', 'owner_id' => User::factory()]);
        $this->category = $this->category('narzedzia');
    }

    /** @param array<string, mixed> $state */
    protected function category(string $slug, array $state = [], ?Organization $org = null): RentalCategory
    {
        return RentalCategory::create($state + [
            'organization_id' => ($org ?? $this->org)->id,
            'name' => ucfirst($slug),
            'slug' => $slug,
            'is_active' => true,
        ]);
    }

    /** @param array<string, mixed> $state */
    protected function product(string $name, array $state = []): Service
    {
        return Service::factory()->itemRental()->create($state + [
            'organization_id' => $this->org->id,
            'rental_category_id' => $this->category->id,
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name).'-'.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(6)),
            'quantity_total' => 3,
            'is_active' => true,
        ]);
    }

    protected function products(int $count, string $prefix = 'Produkt'): void
    {
        foreach (range(1, $count) as $i) {
            $this->product(sprintf('%s %02d', $prefix, $i), ['sort_order' => $i]);
        }
    }

    protected function page(string $query = '', ?RentalCategory $category = null): TestResponse
    {
        return $this->get(self::HOST.'/wypozyczalnia/'.($category ?? $this->category)->slug.($query === '' ? '' : '?'.$query));
    }

    /** @return array<int, string> */
    protected function names(TestResponse $response): array
    {
        return collect($response->viewData('services')->items())->pluck('name')->all();
    }
}
