<?php

declare(strict_types=1);

namespace Tests\Feature\Services;

use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * "Similar products" on a product page: siblings from the same rental category first, the rest of the
 * catalogue only fills up to three. Never the product itself, an inactive one, or another tenant's.
 */
class ServiceShowRelatedProductsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private RentalCategory $a;

    private RentalCategory $b;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);
        $this->withoutMiddleware([ThrottleRequests::class]);

        $this->org = Organization::factory()->equipmentRental()->create(['slug' => 'rel', 'owner_id' => User::factory()]);
        $this->a = $this->category('a');
        $this->b = $this->category('b');
    }

    private function category(string $slug, ?Organization $org = null): RentalCategory
    {
        return RentalCategory::create(['organization_id' => ($org ?? $this->org)->id, 'name' => $slug, 'slug' => $slug, 'is_active' => true]);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function product(string $slug, ?RentalCategory $category, int $sort, array $state = [], ?Organization $org = null): Service
    {
        return Service::factory()->itemRental()->create($state + [
            'organization_id' => ($org ?? $this->org)->id,
            'rental_category_id' => $category?->id,
            'slug' => $slug,
            'name' => $slug,
            'sort_order' => $sort,
            'is_active' => true,
        ]);
    }

    /** @return array<int, string> slugs, in display order */
    private function related(string $slug): array
    {
        $product = Service::where('organization_id', $this->org->id)->where('slug', $slug)->firstOrFail();
        $response = $this->get('http://rel.registro.local'.$product->publicUrl(false));
        $response->assertOk();

        return $response->viewData('relatedServices')->pluck('slug')->all();
    }

    public function test_siblings_from_the_same_category_come_before_the_rest_of_the_catalogue(): void
    {
        // The B products sort first in the catalogue: without the category rule they would win.
        $this->product('b1', $this->b, 1);
        $this->product('b2', $this->b, 2);
        $this->product('a-main', $this->a, 10);
        $this->product('a1', $this->a, 11);
        $this->product('a2', $this->a, 12);
        $this->product('a3', $this->a, 13);
        $this->product('a4', $this->a, 14);

        $this->assertSame(['a1', 'a2', 'a3'], $this->related('a-main'));
    }

    public function test_with_fewer_than_three_siblings_the_rest_fills_up_in_catalogue_order(): void
    {
        $this->product('b1', $this->b, 1);
        $this->product('b2', $this->b, 2);
        $this->product('a-main', $this->a, 10);
        $this->product('a1', $this->a, 11);

        $this->assertSame(['a1', 'b1', 'b2'], $this->related('a-main'));
    }

    public function test_a_product_without_a_category_keeps_catalogue_order(): void
    {
        $this->product('b1', $this->b, 3);
        $this->product('a1', $this->a, 1);
        $this->product('loose-main', null, 5);
        $this->product('loose-2', null, 2);

        $this->assertSame(['a1', 'loose-2', 'b1'], $this->related('loose-main'));
    }

    public function test_never_the_product_itself_an_inactive_one_or_another_tenants(): void
    {
        $other = Organization::factory()->equipmentRental()->create(['slug' => 'other', 'owner_id' => User::factory()]);
        $this->product('main', $this->a, 10);
        $this->product('inactive', $this->a, 11, ['is_active' => false]);
        $this->product('foreign', $this->category('a2', $other), 12, org: $other);
        $this->product('ok', $this->a, 13);

        $related = $this->related('main');

        $this->assertSame(['ok'], $related);
    }

    public function test_a_time_slot_product_gets_only_published_time_slot_products(): void
    {
        $slot = fn (string $slug, array $state = []) => Service::factory()->create($state + [
            'organization_id' => $this->org->id,
            'slug' => $slug,
            'name' => $slug,
            'is_active' => true,
            'published_at' => now()->subDay(),
        ]);

        $slot('main-slot', ['sort_order' => 1]);
        $slot('published', ['sort_order' => 2]);
        $slot('draft', ['sort_order' => 3, 'published_at' => null]);
        $slot('scheduled', ['sort_order' => 4, 'published_at' => now()->addDay()]);
        $this->product('a-rental', $this->a, 5);

        $this->assertSame(['published'], $this->related('main-slot'));
    }

    public function test_the_related_products_cost_one_query(): void
    {
        $this->product('main', $this->a, 1);
        $this->product('a1', $this->a, 2);
        $this->product('b1', $this->b, 3);

        DB::enableQueryLog();
        $this->related('main');
        $queries = collect(DB::getQueryLog())
            ->filter(fn (array $q): bool => preg_match('/\bfrom\s+[`"]?services[`"]?\s/i', $q['query']) === 1 && str_contains($q['query'], 'limit 3'));

        $this->assertCount(1, $queries, 'the category preference must be an ORDER BY, not a second query');
    }
}
