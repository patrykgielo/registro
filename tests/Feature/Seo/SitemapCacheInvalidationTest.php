<?php

declare(strict_types=1);

namespace Tests\Feature\Seo;

use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A rental product's sitemap URL contains its category's slug (Service::publicUrl()), and the sitemap is
 * cached per tenant for an hour. So the cache must be dropped when a product's address or visibility
 * changes, when a category's slug / activity changes, and when either is deleted - but NOT for a save
 * that changes nothing the sitemap shows (a catalogue import saves hundreds of products).
 */
class SitemapCacheInvalidationTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    private Organization $other;

    private RentalCategory $category;

    private Service $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->equipmentRental()->create(['owner_id' => User::factory()]);
        $this->other = Organization::factory()->equipmentRental()->create(['owner_id' => User::factory()]);
        $this->category = RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Narzędzia', 'slug' => 'narzedzia', 'is_active' => true]);
        $this->product = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id, 'rental_category_id' => $this->category->id,
            'slug' => 'wiertarka', 'name' => 'Wiertarka', 'is_active' => true, 'sort_order' => 1,
        ]);

        $this->warm();
    }

    private function warm(): void
    {
        Cache::put("sitemap:{$this->org->id}", '<urlset/>', 3600);
        Cache::put("sitemap:{$this->other->id}", '<urlset/>', 3600);
    }

    private function mine(): bool
    {
        return Cache::has("sitemap:{$this->org->id}");
    }

    private function assertFlushedForThisTenantOnly(string $why): void
    {
        $this->assertFalse($this->mine(), "must flush: {$why}");
        $this->assertTrue(Cache::has("sitemap:{$this->other->id}"), 'another tenant\'s sitemap is untouched');
    }

    public function test_the_cache_is_warm_before_each_change(): void
    {
        $this->assertTrue($this->mine());
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function productChangesThatMoveAnAddress(): array
    {
        return [
            'slug' => [['slug' => 'wiertarka-2']],
            'deactivated' => [['is_active' => false]],
            'published_at' => [['published_at' => '2030-01-01 00:00:00']],
        ];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('productChangesThatMoveAnAddress')]
    public function test_a_product_change_that_moves_or_hides_its_url_flushes_the_sitemap(array $change): void
    {
        $this->product->update($change);

        $this->assertFlushedForThisTenantOnly(array_key_first($change));
    }

    public function test_moving_a_product_to_another_category_flushes_the_sitemap(): void
    {
        $second = RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Ogród', 'slug' => 'ogrod', 'is_active' => true]);
        $this->warm();

        $this->product->update(['rental_category_id' => $second->id]);

        $this->assertFlushedForThisTenantOnly('rental_category_id');
    }

    public function test_creating_and_deleting_a_product_flush_the_sitemap(): void
    {
        $new = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id, 'rental_category_id' => null, 'slug' => 'mlot', 'name' => 'Młot', 'is_active' => true,
        ]);
        $this->assertFlushedForThisTenantOnly('created');

        $this->warm();
        $new->delete();
        $this->assertFlushedForThisTenantOnly('deleted');
    }

    public function test_a_save_that_changes_nothing_the_sitemap_shows_keeps_the_cache(): void
    {
        $this->product->update(['sort_order' => 7, 'name' => 'Wiertarka udarowa']);

        $this->assertTrue($this->mine());
    }

    public function test_a_category_slug_change_flushes_the_sitemap(): void
    {
        $this->category->update(['slug' => 'narzedzia-reczne']);

        $this->assertFlushedForThisTenantOnly('category slug');
    }

    public function test_a_category_deactivation_flushes_the_sitemap(): void
    {
        $this->category->update(['is_active' => false]);

        $this->assertFlushedForThisTenantOnly('category is_active');
    }

    public function test_creating_and_deleting_a_category_flush_the_sitemap(): void
    {
        $new = RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Ogród', 'slug' => 'ogrod', 'is_active' => true]);
        $this->assertFlushedForThisTenantOnly('category created');

        $this->warm();
        $new->delete();
        $this->assertFlushedForThisTenantOnly('category deleted');
    }

    public function test_a_category_rename_keeps_the_cache(): void
    {
        $this->category->update(['name' => 'Narzędzia ręczne', 'sort_order' => 4, 'description' => 'x']);

        $this->assertTrue($this->mine());
    }
}
