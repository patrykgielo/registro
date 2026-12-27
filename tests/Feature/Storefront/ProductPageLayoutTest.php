<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

/**
 * On a phone the product page is one column in DOM order: name, then price and calendar, then specs and related
 * products. The desktop columns come from grid placement only, so the source order is what a phone shows.
 */
class ProductPageLayoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);
        $this->withoutMiddleware([ThrottleRequests::class]);
    }

    private function position(string $html, string $tag, string $text): int
    {
        $found = preg_match(
            '#<'.$tag.'\b[^>]*>\s*'.preg_quote(e($text), '#').'\s*</'.$tag.'>#u',
            $html,
            $match,
            PREG_OFFSET_CAPTURE,
        );

        $this->assertSame(1, $found, "no <{$tag}> '{$text}' on the page");

        return $match[0][1];
    }

    public function test_the_price_comes_after_the_name_and_before_specs_and_related_products(): void
    {
        $org = Organization::factory()->equipmentRental()->create(['slug' => 'uklad', 'owner_id' => User::factory()]);
        $category = RentalCategory::create(['organization_id' => $org->id, 'name' => 'Sprzęt', 'slug' => 'sprzet', 'is_active' => true]);
        $attributes = ['organization_id' => $org->id, 'rental_category_id' => $category->id, 'price_per_day' => 120];

        $product = Service::factory()->itemRental()->create($attributes + [
            'name' => 'Zagęszczarka',
            'slug' => 'zageszczarka',
            'metadata' => ['specs' => [['label' => 'Masa', 'value' => '90', 'unit' => 'kg']]],
        ]);
        Service::factory()->itemRental()->create($attributes + ['name' => 'Ubijak', 'slug' => 'ubijak']);

        $html = $this->get('http://uklad.registro.local'.$product->publicUrl(false))->assertOk()->getContent();

        $name = $this->position($html, 'h1', 'Zagęszczarka');
        $price = $this->position($html, 'h2', __('services.show.pricing'));
        $specs = $this->position($html, 'h2', __('services.show.specs'));
        $related = $this->position($html, 'h2', __('services.show.related_products'));

        $this->assertLessThan($price, $name, 'the name is above the price');
        $this->assertLessThan($specs, $price, 'the price is above the specs');
        $this->assertLessThan($related, $specs, 'the related products close the page');
    }
}
