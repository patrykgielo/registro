<?php

declare(strict_types=1);

namespace Tests\Feature\Rental;

use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\User;
use App\Support\ContentGrid\ServiceGridCriteria;
use App\Support\ContentGrid\ServiceGridQuery;
use App\Support\ContentGridResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Offer phase 3: a rental item's address contains its category, so every page that prints several
 * product links must load the categories in ONE query. The check is a ratio, not a number: the same
 * page with 2 and with 8 products (each in a category of its own - the worst case for a lazy load)
 * runs the same number of queries. Compares counts only, so it holds on SQLite and MySQL alike.
 */
class RentalProductLinksQueryCountTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);
        $this->withoutMiddleware([ThrottleRequests::class]);
        Cache::flush();

        $this->org = Organization::factory()->equipmentRental()->create(['slug' => 'wyp', 'owner_id' => User::factory()]);
    }

    /** Adds $count rental products, each in a category of its own. */
    private function addProducts(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->n++;
            $category = RentalCategory::create(['organization_id' => $this->org->id, 'name' => "K{$this->n}", 'slug' => "k{$this->n}", 'is_active' => true]);
            Service::factory()->itemRental()->create([
                'organization_id' => $this->org->id, 'rental_category_id' => $category->id,
                'slug' => "p{$this->n}", 'name' => "P{$this->n}", 'is_active' => true, 'sort_order' => $this->n,
            ]);
        }
    }

    private function queriesFor(callable $work): int
    {
        $this->app->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $work();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }

    private function visit(string $path): int
    {
        $this->get("http://wyp.registro.local{$path}")->assertOk(); // warm-up: tenant lookup, settings

        return $this->queriesFor(fn () => $this->get("http://wyp.registro.local{$path}")->assertOk());
    }

    public function test_the_rental_index_does_not_query_a_category_per_tile(): void
    {
        $this->addProducts(2);
        $few = $this->visit('/wypozyczalnia');
        $this->addProducts(4);

        $this->assertSame($few, $this->visit('/wypozyczalnia'));
    }

    public function test_the_uslugi_listing_does_not_query_a_category_per_tile(): void
    {
        $this->addProducts(2);
        $few = $this->visit('/uslugi');
        $this->addProducts(6);

        $this->assertSame($few, $this->visit('/uslugi'));
    }

    public function test_a_category_page_needs_no_category_query_per_tile(): void
    {
        $category = RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Jedna', 'slug' => 'jedna', 'is_active' => true]);
        $add = function (int $count) use ($category) {
            for ($i = 0; $i < $count; $i++) {
                $this->n++;
                Service::factory()->itemRental()->create([
                    'organization_id' => $this->org->id, 'rental_category_id' => $category->id,
                    'slug' => "p{$this->n}", 'name' => "P{$this->n}", 'is_active' => true, 'sort_order' => $this->n,
                ]);
            }
        };

        $add(2);
        $few = $this->visit('/wypozyczalnia/jedna');
        $add(6);

        $this->assertSame($few, $this->visit('/wypozyczalnia/jedna'));
    }

    public function test_the_related_products_of_a_product_page_do_not_query_a_category_each(): void
    {
        // One related tile (each in a category of its own), then three: a lazy load adds a query per tile.
        $this->addProducts(2);
        $few = $this->visit('/wypozyczalnia/k1/p1');
        $this->addProducts(2);

        $this->assertSame($few, $this->visit('/wypozyczalnia/k1/p1'));
    }

    public function test_the_content_grid_loads_categories_in_one_query(): void
    {
        $this->addProducts(2);
        $ids = fn () => Service::where('organization_id', $this->org->id)->pluck('id')->all();

        $manual = fn () => ContentGridResolver::resolveItems('services', $ids())->each->publicUrl();
        $few = $this->queriesFor($manual);
        $this->addProducts(6);
        $this->assertSame($few, $this->queriesFor($manual), 'manual mode');

        $criteria = ServiceGridCriteria::fromBlockData(['limit' => 12]);
        $auto = fn () => ServiceGridQuery::resolve($criteria, $this->org)->each->publicUrl();
        $fewAuto = $this->queriesFor(fn () => ServiceGridQuery::resolve($criteria, $this->org)->take(2)->each->publicUrl());
        $this->assertSame($fewAuto, $this->queriesFor($auto), 'automatic mode');
    }

    public function test_the_sitemap_loads_categories_in_one_query(): void
    {
        // The sitemap is cached for an hour: flush before EACH measured request or the second one is a cache hit.
        $measure = function (): int {
            Cache::flush();

            return $this->queriesFor(fn () => $this->get('http://wyp.registro.local/sitemap.xml')->assertOk());
        };

        $this->addProducts(2);
        $measure(); // warm-up: tenant lookup, settings
        $few = $measure();
        $this->addProducts(6);

        $this->assertSame($few, $measure());
    }
}
