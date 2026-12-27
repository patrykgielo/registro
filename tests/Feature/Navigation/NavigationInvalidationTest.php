<?php

declare(strict_types=1);

namespace Tests\Feature\Navigation;

use App\Models\MenuItem;
use App\Models\Organization;
use App\Models\Promotion;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\User;
use App\Services\NavigationService;
use App\Support\Cms\LinkRef;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Offer phase 2, 2.2: the cached menu follows what its entries point at. Every case FILLS the cache
 * first (a clear that targets a key nobody reads would pass an empty-cache test) and then checks the
 * next real request.
 */
class NavigationInvalidationTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://demo.registro.local';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);

        $this->org = Organization::create([
            'name' => 'Demo Rental',
            'slug' => 'demo',
            'booking_type' => 'item_rental',
            'owner_id' => User::factory()->create()->id,
        ]);
    }

    private function key(string $location = 'header'): string
    {
        return "navigation.menu.v3.{$location}.{$this->org->id}";
    }

    private function html(): string
    {
        $this->app->forgetScopedInstances();

        return $this->get(self::HOST.'/')->assertOk()->getContent();
    }

    private function pointingAt(string $label, LinkRef $ref, string $path): MenuItem
    {
        return MenuItem::factory()->create([
            'organization_id' => $this->org->id, 'label' => $label, 'position' => 1, 'url' => $path, 'url_ref' => $ref->toArray(),
        ]);
    }

    private function warm(): void
    {
        $this->html();
        $this->assertTrue(Cache::has($this->key()), 'the cache must be warm before the change');
    }

    public function test_saving_and_deleting_a_menu_item_clears_the_cache(): void
    {
        $item = MenuItem::factory()->create(['organization_id' => $this->org->id, 'label' => 'Zewnetrzna', 'url' => 'https://example.org']);
        $this->warm();
        $this->assertStringContainsString('Zewnetrzna', $this->html());

        $item->update(['label' => 'Po zmianie']);
        $this->assertFalse(Cache::has($this->key()));
        $html = $this->html();
        $this->assertStringContainsString('Po zmianie', $html);
        $this->assertStringNotContainsString('Zewnetrzna', $html);

        $item->delete();
        $this->assertFalse(Cache::has($this->key()));
        $this->assertStringNotContainsString('Po zmianie', $this->html());
    }

    public function test_a_slug_change_of_the_target_category_is_visible_on_the_next_request(): void
    {
        $category = RentalCategory::factory()->create(['organization_id' => $this->org->id, 'name' => 'Wiertarki', 'slug' => 'wiertarki']);
        $this->pointingAt('Wiertarki', new LinkRef('rental_category', $category->id), '/wypozyczalnia/wiertarki');
        $this->warm();
        $this->assertStringContainsString('href="/wypozyczalnia/wiertarki"', $this->html());

        $category->update(['slug' => 'wiertarki-i-mlotki']);

        $this->assertFalse(Cache::has($this->key()));
        $this->assertStringContainsString('href="/wypozyczalnia/wiertarki-i-mlotki"', $this->html());
    }

    public function test_deactivating_the_target_hides_the_entry_and_reactivating_brings_it_back(): void
    {
        $category = RentalCategory::factory()->create(['organization_id' => $this->org->id, 'name' => 'Wiertarki', 'slug' => 'wiertarki']);
        $this->pointingAt('Wiertarki', new LinkRef('rental_category', $category->id), '/wypozyczalnia/wiertarki');
        $this->warm();

        $category->update(['is_active' => false]);
        $this->assertFalse(Cache::has($this->key()));
        $this->assertStringNotContainsString('Wiertarki', $this->html());

        $category->update(['is_active' => true]);
        $this->assertStringContainsString('Wiertarki', $this->html());
    }

    public function test_a_product_and_a_promotion_target_clear_the_cache_too(): void
    {
        $product = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id, 'rental_category_id' => null, 'name' => 'Wiertarka', 'slug' => 'wiertarka',
        ]);
        $promotion = Promotion::factory()->active()->create(['organization_id' => $this->org->id, 'title' => 'Wiosna', 'slug' => 'wiosna']);
        $this->pointingAt('Produkt w menu', new LinkRef('product', $product->id), '/wypozyczalnia/produkt/wiertarka');
        $this->pointingAt('Promocja w menu', new LinkRef('promotion', $promotion->id), '/promocje/wiosna');
        $this->warm();
        $html = $this->html();
        $this->assertStringContainsString('Produkt w menu', $html);
        $this->assertStringContainsString('Promocja w menu', $html);

        $product->update(['is_active' => false]);
        $this->assertFalse(Cache::has($this->key()));
        $this->assertStringNotContainsString('Produkt w menu', $this->html());

        $promotion->update(['valid_until' => now()->subDay()]);
        $this->assertFalse(Cache::has($this->key()));
        $this->assertStringNotContainsString('Promocja w menu', $this->html());
    }

    public function test_deleting_the_target_clears_the_cache(): void
    {
        $category = RentalCategory::factory()->create(['organization_id' => $this->org->id, 'name' => 'Wiertarki', 'slug' => 'wiertarki']);
        $this->pointingAt('Wiertarki', new LinkRef('rental_category', $category->id), '/wypozyczalnia/wiertarki');
        $this->warm();

        $category->delete();

        $this->assertFalse(Cache::has($this->key()));
        $this->assertStringNotContainsString('Wiertarki', $this->html());
    }

    public function test_a_change_that_cannot_affect_the_menu_leaves_the_cache_alone(): void
    {
        $category = RentalCategory::factory()->create(['organization_id' => $this->org->id, 'name' => 'Wiertarki', 'slug' => 'wiertarki']);
        $this->pointingAt('Wiertarki', new LinkRef('rental_category', $category->id), '/wypozyczalnia/wiertarki');
        $this->warm();

        $category->update(['description' => 'Tylko opis']);

        $this->assertTrue(Cache::has($this->key()), 'a description change does not touch the address or the visibility');
    }

    public function test_clearing_a_tenant_clears_the_current_key_of_both_locations_only_for_that_tenant(): void
    {
        $other = Organization::factory()->itemRental()->create();
        foreach ([$this->org->id, $other->id] as $id) {
            foreach (['header', 'footer'] as $location) {
                Cache::put("navigation.menu.v3.{$location}.{$id}", collect(['x']), 600);
            }
        }

        app(NavigationService::class)->clearCache($this->org->id);

        $this->assertFalse(Cache::has($this->key('header')));
        $this->assertFalse(Cache::has($this->key('footer')));
        $this->assertTrue(Cache::has("navigation.menu.v3.header.{$other->id}"));
        $this->assertTrue(Cache::has("navigation.menu.v3.footer.{$other->id}"));
    }
}
