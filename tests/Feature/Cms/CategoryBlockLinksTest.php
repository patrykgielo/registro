<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Enums\PageLayout;
use App\Models\Organization;
use App\Models\Page;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Every address the category blocks print is the product's or category's own address, and it answers. */
class CategoryBlockLinksTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);
        $this->org = Organization::create(['name' => 'Demo', 'slug' => 'demo', 'booking_type' => 'item_rental', 'owner_id' => User::factory()->create()->id]);
        session(['tenant_id' => $this->org->id]);
    }

    public function test_every_link_of_the_category_blocks_answers(): void
    {
        $products = [];

        foreach (['Młoty' => 'mloty', 'Pilarki' => 'pilarki'] as $name => $slug) {
            $category = $this->category($name, $slug);
            $products[] = $this->product($category, $slug.'-1');
            $products[] = $this->product($category, $slug.'-2');
        }

        $html = $this->pageWithBothBlocks();

        $cards = $this->links($html);
        $expected = [
            route('rental.category', 'mloty'),
            route('rental.category', 'pilarki'),
            ...array_map(fn (Service $product): string => Service::query()->findOrFail($product->id)->publicUrl(), $products),
        ];
        $this->assertEqualsCanonicalizing($expected, array_values(array_unique($cards)));

        // "See all": the catalogue under the tiles and the category under each tab.
        preg_match_all('#<a href="([^"]*/wypozyczalnia[^"]*)"#', $html, $seeAll);

        foreach ([route('rental.index'), route('rental.category', 'mloty'), route('rental.category', 'pilarki')] as $url) {
            $this->assertContains($url, $seeAll[1]);
        }

        foreach (array_unique([...$cards, ...$seeAll[1]]) as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_the_blocks_leave_out_a_category_without_an_address_but_its_product_stays_reachable(): void
    {
        $this->product($this->category('Młoty', 'mloty'), 'mlot');
        $nameless = $this->category('???', null);
        $this->assertSame('', $nameless->fresh()->slug);
        $this->product($nameless, 'bez-adresu');

        $html = $this->pageWithBothBlocks();

        $this->assertStringNotContainsString('???', $html);
        $this->assertStringNotContainsString('bez-adresu', $html);

        foreach (['', '?all=1', '?q=bez'] as $query) {
            $this->get('http://demo.registro.local/wypozyczalnia'.$query)->assertOk();
        }

        // Its product stays reachable, at the address of a product without a category.
        $url = Service::query()->where('slug', 'bez-adresu')->sole()->publicUrl();
        $this->assertSame(route('rental.product.uncategorised', 'bez-adresu'), $url);
        $this->get($url)->assertOk();
    }

    private function pageWithBothBlocks(): string
    {
        Page::create([
            'organization_id' => $this->org->id,
            'title' => 'Start',
            'slug' => 'start',
            'layout' => PageLayout::DEFAULT,
            'published_at' => now()->subDay(),
            'content' => [['type' => 'category_tiles', 'data' => []], ['type' => 'product_tabs', 'data' => []]],
        ]);

        $html = $this->get('http://demo.registro.local/start')->assertOk()->getContent();

        return substr($html, (int) strpos($html, '<main'), strrpos($html, '</main>') - (int) strpos($html, '<main'));
    }

    /** @return list<string> */
    private function links(string $html): array
    {
        preg_match_all('#class="product-card__link" href="([^"]+)"#', $html, $matches);

        return $matches[1];
    }

    private function category(string $name, ?string $slug): RentalCategory
    {
        return RentalCategory::create(['organization_id' => $this->org->id, 'name' => $name, 'slug' => $slug, 'is_active' => true]);
    }

    private function product(RentalCategory $category, string $slug): Service
    {
        return Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'rental_category_id' => $category->id,
            'name' => $slug,
            'slug' => $slug,
            'price_per_day' => 100,
            'is_active' => true,
        ]);
    }
}
