<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\User;
use App\Support\Cms\LinkRef;
use App\Support\Cms\LinkResolver;
use App\Support\Cms\LinkTargetMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Offer phase 3, 3.5: pointers to a product resolve to the product's own address (category in the
 * path), and the reverse - a stored PATH becomes a pointer - understands the two new shapes and
 * refuses everything that would not resolve back to the very same path.
 */
class RentalProductLinkTargetsTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private RentalCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->equipmentRental()->create(['owner_id' => User::factory()]);
        $this->category = RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Narzędzia', 'slug' => 'narzedzia', 'is_active' => true]);
    }

    /** @param array<string, mixed> $state */
    private function rental(string $slug, ?RentalCategory $category = null, array $state = []): Service
    {
        return Service::factory()->itemRental()->create($state + [
            'organization_id' => $this->org->id,
            'rental_category_id' => $category?->id,
            'slug' => $slug,
            'name' => "Produkt {$slug}",
            'is_active' => true,
        ]);
    }

    private function slot(string $slug): Service
    {
        return Service::factory()->create([
            'organization_id' => $this->org->id, 'slug' => $slug, 'name' => "Usługa {$slug}",
            'is_active' => true, 'published_at' => now()->subDay(),
        ]);
    }

    private function resolver(): LinkResolver
    {
        return app(LinkResolver::class);
    }

    private function matcher(): LinkTargetMatcher
    {
        return app(LinkTargetMatcher::class);
    }

    private function match(string $path): ?string
    {
        $ref = $this->matcher()->match($path, $this->org);

        return $ref === null ? null : $ref->type.':'.$ref->id;
    }

    // ------------------------------------------------------------------ pointer -> path

    public function test_a_product_pointer_resolves_to_the_address_with_its_category(): void
    {
        $withCategory = $this->rental('wiertarka', $this->category);
        $without = $this->rental('mlot');
        $slot = $this->slot('mycie');

        $this->assertSame('/wypozyczalnia/narzedzia/wiertarka', $this->resolver()->hrefFor('/x', (new LinkRef('product', $withCategory->id))->toArray(), $this->org));
        $this->assertSame('/wypozyczalnia/produkt/mlot', $this->resolver()->hrefFor('/x', (new LinkRef('product', $without->id))->toArray(), $this->org));
        $this->assertSame('/uslugi/mycie', $this->resolver()->hrefFor('/x', (new LinkRef('product', $slot->id))->toArray(), $this->org));
    }

    public function test_resolving_many_products_costs_the_same_number_of_queries_as_resolving_few(): void
    {
        $few = [];
        foreach (range(1, 2) as $i) {
            $few[] = new LinkRef('product', $this->rental("a{$i}", RentalCategory::create(['organization_id' => $this->org->id, 'name' => "K{$i}", 'slug' => "k{$i}"]))->id);
        }
        $many = $few;
        foreach (range(3, 10) as $i) {
            $many[] = new LinkRef('product', $this->rental("a{$i}", RentalCategory::create(['organization_id' => $this->org->id, 'name' => "K{$i}", 'slug' => "k{$i}"]))->id);
        }

        $count = function (array $refs): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app()->forgetInstance(LinkResolver::class);
            $resolver = app(LinkResolver::class);
            $resolver->warm($refs, $this->org); // the batch every renderer does first
            foreach ($refs as $ref) {
                $resolver->resolve($ref, $this->org);
            }
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $this->assertSame($count($few), $count($many), 'one batch for all products - a category lookup per product would grow with the list');
    }

    // ------------------------------------------------------------------ path -> pointer

    public function test_the_matcher_recognises_both_rental_product_shapes(): void
    {
        $withCategory = $this->rental('wiertarka', $this->category);
        $without = $this->rental('mlot');

        $this->assertSame("product:{$withCategory->id}", $this->match('/wypozyczalnia/narzedzia/wiertarka'));
        $this->assertSame("product:{$without->id}", $this->match('/wypozyczalnia/produkt/mlot'));
        $this->assertSame("product:{$withCategory->id}", $this->match('/wypozyczalnia/narzedzia/wiertarka/'), 'a trailing slash is the same address');
    }

    public function test_the_matcher_refuses_a_path_that_would_not_resolve_back_to_itself(): void
    {
        $this->rental('wiertarka', $this->category);
        $this->rental('mlot');
        RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Ogród', 'slug' => 'ogrod', 'is_active' => true]);

        $this->assertNull($this->match('/wypozyczalnia/ogrod/wiertarka'), 'wrong category');
        $this->assertNull($this->match('/wypozyczalnia/produkt/wiertarka'), 'it has a category, so not under "produkt"');
        $this->assertNull($this->match('/wypozyczalnia/narzedzia/mlot'), 'it has no category');
        $this->assertNull($this->match('/wypozyczalnia/narzedzia/nie-ma'), 'no such product');
        $this->assertNull($this->match('/wypozyczalnia/narzedzia/wiertarka/zapytaj'), 'a fourth segment is not a product');
        $this->assertNull($this->match('/inne/narzedzia/wiertarka'), 'not under /wypozyczalnia');
    }

    public function test_the_old_uslugi_address_of_a_rental_item_is_never_turned_into_a_pointer(): void
    {
        $rental = $this->rental('wiertarka', $this->category);
        $slot = $this->slot('mycie');

        $this->assertNull($this->match('/uslugi/wiertarka'), 'a 404 since phase 3: its pointer would resolve elsewhere');
        $this->assertSame("product:{$slot->id}", $this->match('/uslugi/mycie'), 'a time-slot service keeps its address');
        $this->assertNotNull($rental);
    }

    public function test_a_time_slot_service_is_not_matched_under_wypozyczalnia(): void
    {
        $this->slot('mycie');

        $this->assertNull($this->match('/wypozyczalnia/produkt/mycie'));
        $this->assertNull($this->match('/wypozyczalnia/narzedzia/mycie'));
    }

    public function test_a_hidden_product_is_not_matched(): void
    {
        $this->rental('ukryty', $this->category, ['is_active' => false]);

        $this->assertNull($this->match('/wypozyczalnia/narzedzia/ukryty'));
    }

    public function test_a_product_in_an_inactive_category_is_still_matched_because_its_page_is_reachable(): void
    {
        // D7: the product page stays reachable under its category even when the category page is not.
        $inactive = RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Wycofane', 'slug' => 'wycofane', 'is_active' => false]);
        $product = $this->rental('stary', $inactive);

        $this->assertSame("product:{$product->id}", $this->match('/wypozyczalnia/wycofane/stary'));
    }

    public function test_the_matcher_does_not_reach_into_another_tenant(): void
    {
        $other = Organization::factory()->equipmentRental()->create(['owner_id' => User::factory()]);
        $otherCategory = RentalCategory::create(['organization_id' => $other->id, 'name' => 'Narzędzia', 'slug' => 'narzedzia', 'is_active' => true]);
        Service::factory()->itemRental()->create([
            'organization_id' => $other->id, 'rental_category_id' => $otherCategory->id, 'slug' => 'cudzy', 'name' => 'Cudzy', 'is_active' => true,
        ]);

        $this->assertNull($this->match('/wypozyczalnia/narzedzia/cudzy'));
    }
}
