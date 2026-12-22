<?php

declare(strict_types=1);

namespace Tests\Feature\Navigation;

use App\Models\MenuItem;
use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\User;
use App\Support\Cms\LinkRef;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * A rental product's address contains its category's slug, so BOTH a product moving to another
 * category and a category being renamed change the href of a menu entry pointing at the product -
 * the cached menu must follow on the next request (fills the cache first: a clear aimed at a key
 * nobody reads would pass an empty-cache test).
 */
class RentalProductMenuInvalidationTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://demo.registro.local';

    private Organization $org;

    private Service $product;

    private RentalCategory $first;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);

        $this->org = Organization::create([
            'name' => 'Demo Rental', 'slug' => 'demo', 'booking_type' => 'item_rental', 'owner_id' => User::factory()->create()->id,
        ]);
        $this->first = RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Pierwsza', 'slug' => 'pierwsza', 'is_active' => true]);
        $this->product = Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id, 'rental_category_id' => $this->first->id, 'name' => 'Wiertarka', 'slug' => 'wiertarka', 'is_active' => true,
        ]);
        MenuItem::factory()->create([
            'organization_id' => $this->org->id, 'label' => 'Wiertarka w menu', 'position' => 1,
            'url' => '/wypozyczalnia/pierwsza/wiertarka', 'url_ref' => (new LinkRef('product', $this->product->id))->toArray(),
        ]);
    }

    private function key(): string
    {
        return "navigation.menu.v3.header.{$this->org->id}";
    }

    private function html(): string
    {
        $this->app->forgetScopedInstances();

        return $this->get(self::HOST.'/')->assertOk()->getContent();
    }

    private function warm(): void
    {
        $this->assertStringContainsString('href="/wypozyczalnia/pierwsza/wiertarka"', $this->html());
        $this->assertTrue(Cache::has($this->key()), 'the cache must be warm before the change');
    }

    public function test_moving_a_product_to_another_category_changes_the_menu_link(): void
    {
        $second = RentalCategory::create(['organization_id' => $this->org->id, 'name' => 'Druga', 'slug' => 'druga', 'is_active' => true]);
        $this->warm();

        $this->product->update(['rental_category_id' => $second->id]);

        $this->assertFalse(Cache::has($this->key()));
        $html = $this->html();
        $this->assertStringContainsString('href="/wypozyczalnia/druga/wiertarka"', $html);
        $this->assertStringNotContainsString('href="/wypozyczalnia/pierwsza/wiertarka"', $html);
    }

    public function test_taking_a_product_out_of_its_category_changes_the_menu_link(): void
    {
        $this->warm();

        $this->product->update(['rental_category_id' => null]);

        $this->assertFalse(Cache::has($this->key()));
        $this->assertStringContainsString('href="/wypozyczalnia/produkt/wiertarka"', $this->html());
    }

    public function test_renaming_the_category_changes_the_link_of_the_products_in_it(): void
    {
        $this->warm();

        $this->first->update(['slug' => 'pierwsza-nowa']);

        $this->assertFalse(Cache::has($this->key()));
        $this->assertStringContainsString('href="/wypozyczalnia/pierwsza-nowa/wiertarka"', $this->html());
    }
}
