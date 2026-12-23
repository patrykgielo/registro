<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Enums\ProductCardStyle;
use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Support\Storefront\ProductCardData;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProductCardDataQueryTest extends TestCase
{
    use RefreshDatabase;

    public function test_building_the_tiles_runs_no_queries_when_the_category_is_loaded(): void
    {
        $org = Organization::factory()->equipmentRental()->create();
        $category = RentalCategory::factory()->create(['organization_id' => $org->id]);
        foreach (['mlot', 'pompa', 'osuszacz'] as $slug) {
            Service::factory()->itemRental()->create([
                'organization_id' => $org->id,
                'rental_category_id' => $category->id,
                'name' => $slug,
                'slug' => $slug,
                'deposit_amount' => 100,
            ]);
        }
        Service::factory()->create(['organization_id' => $org->id, 'features' => ['Mycie']]);

        $services = Service::withoutGlobalScope('organization')->with('category')->where('organization_id', $org->id)->get();
        $this->assertCount(4, $services);

        Model::preventLazyLoading();
        DB::enableQueryLog();

        try {
            foreach ($services as $service) {
                ProductCardData::fromService($service, ProductCardStyle::Technical);
            }

            $this->assertSame([], DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            Model::preventLazyLoading(false);
        }
    }
}
