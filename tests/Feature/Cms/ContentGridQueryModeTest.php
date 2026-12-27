<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Enums\PageLayout;
use App\Models\Location;
use App\Models\Organization;
use App\Models\Page;
use App\Models\Post;
use App\Models\Promotion;
use App\Models\Service;
use App\Models\ServiceLocationStock;
use App\Models\User;
use App\Support\ContentGridResolver;
use App\Support\Rental\TileAvailability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * "Siatka treści" in automatic mode on a real public page (offer phase 1, step 1.5): real tenant
 * resolution, real block component. The manual mode must keep behaving exactly as before.
 */
class ContentGridQueryModeTest extends TestCase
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

    /**
     * @param  array<string, mixed>  $blockData
     */
    private function page(array $blockData, string $slug = 'strona-testowa'): Page
    {
        return Page::create([
            'organization_id' => $this->org->id,
            'title' => 'Strona testowa',
            'slug' => $slug,
            'body' => 'Body',
            'layout' => PageLayout::DEFAULT,
            'published_at' => now()->subDay(),
            'content' => [[
                'type' => 'content_grid',
                'data' => $blockData + ['content_type' => 'services', 'columns' => '3', 'heading' => 'Nagłówek siatki'],
            ]],
        ]);
    }

    private function render(string $slug = 'strona-testowa'): string
    {
        // php-fpm builds a fresh container per request; the test app is reused (see
        // ContentGridVisibilityTest for the LocationContext reason).
        $this->app->forgetScopedInstances();

        return $this->get(self::HOST.'/'.$slug)->assertOk()->getContent();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function rental(string $name, array $attributes = []): Service
    {
        return Service::factory()->itemRental()->create([
            'organization_id' => $this->org->id,
            'rental_category_id' => null,
            'name' => $name,
            'slug' => str($name)->slug()->toString(),
        ] + $attributes);
    }

    public function test_a_query_block_renders_exactly_the_products_matching_the_criteria(): void
    {
        $this->rental('Polecana Wiertarka', ['is_popular' => true]);
        $this->rental('Zwykla Szlifierka', ['is_popular' => false]);
        $this->page(['mode' => 'query', 'query' => ['only_featured' => true, 'limit' => 6]]);

        $html = $this->render();

        $this->assertStringContainsString('Polecana Wiertarka', $html);
        $this->assertStringNotContainsString('Zwykla Szlifierka', $html);
        $this->assertStringContainsString('Nagłówek siatki', $html);
    }

    public function test_the_promotion_filter_renders_only_covered_products(): void
    {
        $covered = $this->rental('Objeta Pila');
        $this->rental('Pominieta Pila');
        Promotion::factory()->active()->forServices($covered)->create(['organization_id' => $this->org->id]);
        $this->page(['mode' => 'query', 'query' => ['only_promo' => true]]);

        $html = $this->render();

        $this->assertStringContainsString('Objeta Pila', $html);
        $this->assertStringNotContainsString('Pominieta Pila', $html);
    }

    public function test_a_block_without_a_mode_is_the_manual_picker_as_before(): void
    {
        $picked = $this->rental('Wybrana Reczne');
        $this->rental('Niewybrana Reczne');
        $this->page(['content_items' => [$picked->id]]);

        $html = $this->render();

        $this->assertStringContainsString('Wybrana Reczne', $html);
        $this->assertStringNotContainsString('Niewybrana Reczne', $html);
    }

    public function test_an_explicit_manual_mode_is_the_manual_picker(): void
    {
        $picked = $this->rental('Wybrana Jawnie');
        $this->rental('Niewybrana Jawnie');
        $this->page(['mode' => 'manual', 'content_items' => [$picked->id], 'query' => ['limit' => 24]]);

        $html = $this->render();

        $this->assertStringContainsString('Wybrana Jawnie', $html);
        $this->assertStringNotContainsString('Niewybrana Jawnie', $html);
    }

    public function test_a_query_block_ignores_leftover_manual_picks(): void
    {
        $old = $this->rental('Stary Wybor', ['is_popular' => false]);
        $this->rental('Nowy Wynik', ['is_popular' => true]);
        $this->page(['mode' => 'query', 'content_items' => [$old->id], 'query' => ['only_featured' => true]]);

        $html = $this->render();

        $this->assertStringContainsString('Nowy Wynik', $html);
        $this->assertStringNotContainsString('Stary Wybor', $html);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function corruptedQueries(): array
    {
        return [
            'a string' => ['to nie jest tablica'],
            'null' => [null],
            'a list of numbers' => [[1, 2, 3]],
            'an empty array' => [[]],
            'a number' => [42],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('corruptedQueries')]
    public function test_a_corrupted_query_renders_nothing_and_never_everything(mixed $query): void
    {
        $this->rental('Nie Powinien Sie Pokazac');
        $this->page(['mode' => 'query', 'query' => $query]);

        $html = $this->render();

        $this->assertStringNotContainsString('Nie Powinien Sie Pokazac', $html);
        $this->assertStringNotContainsString('Nagłówek siatki', $html, 'the block renders nothing at all');
    }

    public function test_a_missing_query_key_renders_nothing(): void
    {
        $this->rental('Nie Powinien Sie Pokazac');
        $this->page(['mode' => 'query']);

        $this->assertStringNotContainsString('Nie Powinien Sie Pokazac', $this->render());
    }

    public function test_a_deactivated_product_disappears_and_comes_back_on_activation(): void
    {
        $product = $this->rental('Przelacznik Produkt', ['is_popular' => true]);
        $this->page(['mode' => 'query', 'query' => ['only_featured' => true]]);

        $this->assertStringContainsString('Przelacznik Produkt', $this->render());

        $product->update(['is_active' => false]);
        $this->assertStringNotContainsString('Przelacznik Produkt', $this->render());

        $product->update(['is_active' => true]);
        $this->assertStringContainsString('Przelacznik Produkt', $this->render());
    }

    public function test_another_tenants_product_is_never_rendered(): void
    {
        $foreign = Organization::factory()->create();
        Service::factory()->itemRental()->create([
            'organization_id' => $foreign->id,
            'rental_category_id' => null,
            'name' => 'Cudzy Produkt',
            'slug' => 'cudzy-produkt',
            'is_popular' => true,
        ]);
        $this->rental('Moj Produkt', ['is_popular' => true]);
        $this->page(['mode' => 'query', 'query' => ['only_featured' => true]]);

        $html = $this->render();

        $this->assertStringContainsString('Moj Produkt', $html);
        $this->assertStringNotContainsString('Cudzy Produkt', $html);
    }

    public function test_the_query_mode_is_ignored_for_other_content_types(): void
    {
        $post = fn (string $title) => Post::create(['organization_id' => $this->org->id, 'title' => $title, 'slug' => str($title)->slug()->toString(), 'body' => 'Tresc', 'published_at' => now()->subDay()]);
        $picked = $post('Wybrany Wpis');
        $post('Inny Wpis');

        $this->page([
            'content_type' => 'posts',
            'mode' => 'query',
            'content_items' => [$picked->id],
            'query' => ['limit' => 24],
        ]);

        $html = $this->render();

        $this->assertStringContainsString('Wybrany Wpis', $html);
        // The site chrome lists latest posts too, so the page text proves nothing about the block:
        // ask the resolver what the block resolves to.
        $this->assertSame(
            ['Wybrany Wpis'],
            ContentGridResolver::resolve('posts', ['mode' => 'query', 'content_items' => [$picked->id], 'query' => ['limit' => 24]])->pluck('title')->all()
        );
    }

    public function test_the_resolver_entry_point_only_switches_for_services(): void
    {
        $this->assertTrue(ContentGridResolver::isQueryMode('services', ['mode' => 'query']));
        $this->assertFalse(ContentGridResolver::isQueryMode('posts', ['mode' => 'query']));
        $this->assertFalse(ContentGridResolver::isQueryMode('services', ['mode' => 'manual']));
        $this->assertFalse(ContentGridResolver::isQueryMode('services', []));
        $this->assertFalse(ContentGridResolver::isQueryMode('services', 'garbage'));
        $this->assertCount(0, ContentGridResolver::resolve('services', 'garbage'));
        $this->assertCount(0, ContentGridResolver::resolve(['x'], ['mode' => 'query']));
    }

    public function test_the_number_of_queries_does_not_grow_with_the_number_of_cards(): void
    {
        foreach (range(1, 30) as $i) {
            $this->rental('Karta Numer '.$i, ['sort_order' => $i]);
        }
        $this->page(['mode' => 'query', 'query' => ['limit' => 10]], 'dziesiec');
        $this->page(['mode' => 'query', 'query' => ['limit' => 24]], 'dwadziescia-cztery');

        // Warm the request-independent caches (navigation etc.) so a cold-vs-warm difference cannot
        // masquerade as a per-card effect.
        $this->render('dziesiec');
        $this->render('dwadziescia-cztery');

        DB::enableQueryLog();
        $this->render('dziesiec');
        $few = count(DB::getQueryLog());
        DB::flushQueryLog();
        $many = $this->renderCounting('dwadziescia-cztery');
        DB::disableQueryLog();

        $this->assertSame($few, $many, "10 cards cost {$few} queries, 24 cards cost {$many}");
    }

    private function renderCounting(string $slug): int
    {
        $this->render($slug);

        return count(DB::getQueryLog());
    }

    public function test_a_rental_tile_shows_the_stock_of_the_selected_branch(): void
    {
        $gdansk = Location::factory()->for($this->org, 'organization')->create(['is_active' => true, 'name' => 'Gdansk']);
        $warszawa = Location::factory()->for($this->org, 'organization')->create(['is_active' => true, 'name' => 'Warszawa']);
        $product = $this->rental('Kafelek Ze Stanem', ['is_popular' => true, 'quantity_total' => 99]);
        foreach ([[$gdansk, 3], [$warszawa, 7]] as [$location, $quantity]) {
            ServiceLocationStock::create([
                'organization_id' => $this->org->id,
                'service_id' => $product->id,
                'location_id' => $location->id,
                'quantity' => $quantity,
                'is_active' => true,
            ]);
        }
        $this->page(['mode' => 'query', 'query' => ['only_featured' => true]]);

        $this->app->forgetScopedInstances();
        $this->withSession(['selected_location_id' => $gdansk->id])->get(self::HOST.'/strona-testowa')
            ->assertOk()->assertSee('Dostępne: 3 szt.');

        $this->app->forgetScopedInstances();
        $this->withSession(['selected_location_id' => $warszawa->id])->get(self::HOST.'/strona-testowa')
            ->assertOk()->assertSee('Dostępne: 7 szt.');
    }

    public function test_without_a_selected_branch_a_tile_prints_no_count(): void
    {
        $branches = Location::factory()->for($this->org, 'organization')->count(2)->create(['is_active' => true]);
        $product = $this->rental('Kafelek Bez Oddzialu', ['quantity_total' => 9]);
        $this->page(['content_items' => [$product->id]]);

        $html = $this->render();

        $this->assertStringContainsString('Kafelek Bez Oddzialu', $html);
        $this->assertStringNotContainsString('Dostępne:', $html);
        $this->assertStringNotContainsString('Obecnie niedostępne', $html);
        $this->assertCount(2, $branches);
        // The number handed to the grid is still the combined total.
        $this->assertSame([$product->id => 9], app(TileAvailability::class)->for(collect([$product])));
    }

    public function test_a_single_branch_tenant_gets_the_number_but_no_count_on_the_tile(): void
    {
        $location = Location::factory()->for($this->org, 'organization')->create(['is_active' => true]);
        $product = $this->rental('Jeden Oddzial', ['quantity_total' => 99]);
        ServiceLocationStock::create([
            'organization_id' => $this->org->id,
            'service_id' => $product->id,
            'location_id' => $location->id,
            'quantity' => 4,
            'is_active' => true,
        ]);
        $this->page(['content_items' => [$product->id]]);

        $html = $this->render();

        $this->assertStringContainsString('Jeden Oddzial', $html);
        $this->assertStringNotContainsString('Dostępne:', $html);
        $this->assertStringNotContainsString('Obecnie niedostępne', $html);
        $this->assertSame([$product->id => 4], app(TileAvailability::class)->for(collect([$product])));
    }

    public function test_a_tenant_without_branches_gets_no_count_on_the_tile(): void
    {
        $product = $this->rental('Bez Oddzialow', ['quantity_total' => 9]);
        $this->page(['content_items' => [$product->id]]);

        $html = $this->render();

        $this->assertStringContainsString('Bez Oddzialow', $html);
        $this->assertStringNotContainsString('Dostępne:', $html);
        $this->assertSame([$product->id => 9], app(TileAvailability::class)->for(collect([$product])));
    }

    public function test_a_manual_block_also_shows_the_stock_badge(): void
    {
        [$location] = Location::factory()->for($this->org, 'organization')->count(2)->create(['is_active' => true]);
        $product = $this->rental('Reczny Ze Stanem', ['quantity_total' => 99]);
        ServiceLocationStock::create([
            'organization_id' => $this->org->id,
            'service_id' => $product->id,
            'location_id' => $location->id,
            'quantity' => 4,
            'is_active' => true,
        ]);
        $this->page(['content_items' => [$product->id]]);
        $this->withSession(['selected_location_id' => $location->id]);

        $this->assertStringContainsString('Dostępne: 4 szt.', $this->render());
    }

    public function test_the_see_all_link_renders_under_the_grid_with_its_label(): void
    {
        $this->rental('Z Linkiem', ['is_popular' => true]);
        $this->page(['mode' => 'query', 'query' => [
            'only_featured' => true,
            'see_all_url' => '/wypozyczalnia',
            'see_all_label' => 'Caly katalog',
        ]]);

        $html = $this->render();

        $this->assertMatchesRegularExpression('#<a href="/wypozyczalnia"[^>]*>\s*Caly katalog\s*</a>#', $html);
    }

    public function test_the_see_all_link_uses_the_translated_default_label(): void
    {
        $this->rental('Z Linkiem Domyslnym', ['is_popular' => true]);
        $this->page(['mode' => 'query', 'query' => ['only_featured' => true, 'see_all_url' => 'https://example.com/katalog']]);

        $html = $this->render();

        $this->assertMatchesRegularExpression('#<a href="https://example.com/katalog"[^>]*>\s*'.preg_quote(__('storefront.cms.see_all'), '#').'\s*</a>#', $html);
    }

    public function test_an_unsafe_see_all_link_is_not_rendered(): void
    {
        $this->rental('Z Zlym Linkiem', ['is_popular' => true]);
        $this->page(['mode' => 'query', 'query' => ['only_featured' => true, 'see_all_url' => 'javascript:alert(1)']]);

        $html = $this->render();

        $this->assertStringContainsString('Z Zlym Linkiem', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString(__('storefront.cms.see_all'), $html);
    }

    public function test_no_see_all_link_without_a_url(): void
    {
        $this->rental('Bez Linku', ['is_popular' => true]);
        $this->page(['mode' => 'query', 'query' => ['only_featured' => true]]);

        $this->assertStringNotContainsString(__('storefront.cms.see_all'), $this->render());
    }

    public function test_an_empty_result_renders_no_block(): void
    {
        $this->rental('Zwykly', ['is_popular' => false]);
        $this->page(['mode' => 'query', 'query' => ['only_featured' => true]]);

        $this->assertStringNotContainsString('Nagłówek siatki', $this->render());
    }
}
