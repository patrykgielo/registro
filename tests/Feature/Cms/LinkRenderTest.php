<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Enums\PageLayout;
use App\Models\Organization;
use App\Models\Page;
use App\Models\PortfolioItem;
use App\Models\Promotion;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Offer phase 2, step 2.1, on real public pages (real tenant resolution): a stored pointer decides the
 * href, an unreachable target removes the element, nothing a pointer holds can reach another tenant.
 */
class LinkRenderTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://demo.registro.local';

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.domain' => 'registro.local']);
        $this->withoutMiddleware([ThrottleRequests::class]);

        $this->org = Organization::create([
            'name' => 'Demo Rental',
            'slug' => 'demo',
            'booking_type' => 'item_rental',
            'owner_id' => User::factory()->create()->id,
        ]);
    }

    private function category(string $slug, bool $active = true, ?Organization $org = null): RentalCategory
    {
        return RentalCategory::factory()->create([
            'organization_id' => ($org ?? $this->org)->id,
            'name' => 'Kategoria '.$slug,
            'slug' => $slug,
            'is_active' => $active,
        ]);
    }

    /**
     * @param  array<int, array{type: string, data: array<string, mixed>}>  $blocks
     */
    private function page(array $blocks, PageLayout $layout = PageLayout::DEFAULT, string $slug = 'testowa'): Page
    {
        return Page::create([
            'organization_id' => $this->org->id,
            'title' => 'Strona testowa',
            'slug' => $slug,
            'layout' => $layout,
            'published_at' => now()->subDay(),
            'content' => $blocks,
        ]);
    }

    private function html(string $path = 'testowa'): string
    {
        $this->app->forgetScopedInstances();

        return $this->get(self::HOST.'/'.$path)->assertOk()->getContent();
    }

    /**
     * @return array<int, array{type: string, data: array<string, mixed>}>
     */
    private function everyBlockPointingAt(mixed $ref, string $url = '/stare'): array
    {
        return [
            ['type' => 'hero', 'data' => ['title' => 'Hero', 'cta_buttons' => [
                ['text' => 'Przycisk hero', 'url' => $url, 'url_ref' => $ref, 'style' => 'primary'],
                ['text' => 'Sasiad hero', 'url' => '/sasiad', 'style' => 'secondary'],
            ]]],
            ['type' => 'cta_banner', 'data' => ['heading' => 'Baner', 'cta_buttons' => [
                ['text' => 'Przycisk baner', 'url' => $url, 'url_ref' => $ref, 'style' => 'primary'],
            ]]],
            ['type' => 'cta', 'data' => ['heading' => 'Cta', 'button_text' => 'Przycisk cta', 'button_url' => $url, 'button_url_ref' => $ref, 'style' => 'primary']],
        ];
    }

    public function test_pointers_decide_the_href_in_every_block_and_survive_a_slug_change(): void
    {
        $category = $this->category('wiertarki');
        $page = $this->page($this->everyBlockPointingAt(['type' => 'rental_category', 'id' => $category->id]));

        $html = $this->html();

        $this->assertSame(3, substr_count($html, 'href="/wypozyczalnia/wiertarki"'));
        $this->assertStringNotContainsString('href="/stare"', $html);
        $this->assertStringContainsString('href="/sasiad"', $html, 'a button without a pointer is untouched');

        $category->update(['slug' => 'nowy-adres']);

        $html = $this->html();
        $this->assertSame(3, substr_count($html, 'href="/wypozyczalnia/nowy-adres"'));
        $this->assertStringNotContainsString('wiertarki"', $html);
        $this->assertEquals(['type' => 'rental_category', 'id' => $category->id], $page->fresh()->content[0]['data']['cta_buttons'][0]['url_ref']);
    }

    public function test_the_homepage_layout_resolves_pointers_too(): void
    {
        $category = $this->category('wiertarki');
        $this->page($this->everyBlockPointingAt(['type' => 'rental_category', 'id' => $category->id]), PageLayout::HOME);

        $html = $this->html();

        $this->assertSame(2, substr_count($html, 'href="/wypozyczalnia/wiertarki"'), 'hero + banner (the cta block has no renderer in the home layout)');
        $this->assertStringContainsString('Przycisk hero', $html);
    }

    public function test_an_unreachable_target_removes_the_button_and_leaves_the_neighbour(): void
    {
        $category = $this->category('ukryta', active: false);
        $this->page($this->everyBlockPointingAt(['type' => 'rental_category', 'id' => $category->id]));

        $html = $this->html();

        $this->assertStringNotContainsString('Przycisk hero', $html);
        $this->assertStringNotContainsString('Przycisk baner', $html);
        $this->assertStringNotContainsString('Przycisk cta', $html);
        $this->assertStringNotContainsString('href="/wypozyczalnia/ukryta"', $html);
        $this->assertStringNotContainsString('href="/stare"', $html, 'the stored text would lead to the same 404');
        $this->assertStringContainsString('Sasiad hero', $html, 'the other button of the same block stays');
    }

    public function test_a_button_comes_back_when_the_target_does(): void
    {
        $category = $this->category('wraca', active: false);
        $this->page($this->everyBlockPointingAt(['type' => 'rental_category', 'id' => $category->id]));
        $this->assertStringNotContainsString('Przycisk hero', $this->html());

        $category->update(['is_active' => true]);

        $this->assertStringContainsString('href="/wypozyczalnia/wraca"', $this->html());
        $this->assertStringContainsString('Przycisk hero', $this->html());
    }

    public function test_a_deleted_target_removes_the_button(): void
    {
        $promotion = Promotion::factory()->active()->create(['organization_id' => $this->org->id, 'slug' => 'wiosna']);
        $this->page($this->everyBlockPointingAt(['type' => 'promotion', 'id' => $promotion->id]));
        $this->assertStringContainsString('href="/promocje/wiosna"', $this->html());

        $promotion->delete();

        $this->assertStringNotContainsString('Przycisk hero', $this->html());
    }

    public function test_an_expired_promotion_removes_its_button(): void
    {
        $promotion = Promotion::factory()->expired()->create(['organization_id' => $this->org->id, 'slug' => 'stara']);
        $this->page($this->everyBlockPointingAt(['type' => 'promotion', 'id' => $promotion->id]));

        $this->assertStringNotContainsString('Przycisk hero', $this->html());
    }

    public function test_a_pointer_to_another_tenants_object_renders_nothing(): void
    {
        $other = Organization::factory()->itemRental()->create();
        $foreign = $this->category('cudza', org: $other);
        $this->page($this->everyBlockPointingAt(['type' => 'rental_category', 'id' => $foreign->id]));

        $html = $this->html();

        $this->assertStringNotContainsString('Przycisk hero', $html);
        $this->assertStringNotContainsString('cudza', $html);
    }

    public function test_a_valid_pointer_beats_a_hostile_stored_address(): void
    {
        $category = $this->category('wiertarki');
        $this->page($this->everyBlockPointingAt(['type' => 'rental_category', 'id' => $category->id], 'javascript:alert(1)'));

        $html = $this->html();

        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertSame(3, substr_count($html, 'href="/wypozyczalnia/wiertarki"'));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function hostileComputedKeys(): array
    {
        return [
            'javascript string' => ['javascript:alert(1)'],
            'data uri' => ['data:text/html,<script>alert(1)</script>'],
            'quote breaking out' => ['/x" onmouseover="alert(1)'],
            'array' => [['javascript:alert(1)']],
            'null' => [null],
            'int' => [7],
        ];
    }

    /**
     * The hero / banner builders add a computed href next to each stored button. A key of the same name
     * inside the STORED button must never be read as that href.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('hostileComputedKeys')]
    public function test_a_stored_computed_href_key_never_reaches_the_page(mixed $hostile): void
    {
        $category = $this->category('wiertarki');
        $blocks = $this->everyBlockPointingAt(['type' => 'rental_category', 'id' => $category->id]);
        foreach ([0, 1] as $i) {
            $blocks[$i]['data']['cta_buttons'][0]['__href'] = $hostile;
            $blocks[$i]['data']['cta_buttons'][0]['href'] = $hostile;
            $blocks[$i]['data']['cta_buttons'][1]['__href'] = $hostile;
        }
        $this->page($blocks);

        $html = $this->html();

        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringNotContainsString('onmouseover', $html);
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringContainsString('href="/wypozyczalnia/wiertarki"', $html, 'the resolver still decides');
        $this->assertStringContainsString('href="/sasiad"', $html, 'the button without a pointer keeps its own stored address');
    }

    public function test_garbage_pointers_never_break_the_page(): void
    {
        foreach ([['type' => 'page'], 'page:1', [1, 2], ['type' => ['x'], 'id' => 'y'], ['type' => 'rental_category', 'id' => -1], ['type' => 'martian', 'id' => 4]] as $i => $garbage) {
            $this->page($this->everyBlockPointingAt($garbage, '/zapasowy'), slug: "smieci-{$i}");

            $html = $this->html("smieci-{$i}");

            $this->assertStringContainsString('href="/zapasowy"', $html, 'a pointer nobody can read falls back to the stored address');
        }
    }

    public function test_the_see_all_link_follows_its_pointer_and_disappears_with_its_target(): void
    {
        $category = $this->category('wiertarki');
        $this->page([['type' => 'content_grid', 'data' => [
            'content_type' => 'services', 'mode' => 'query', 'columns' => '3', 'heading' => 'Siatka',
            'query' => ['only_featured' => true, 'see_all_url' => '/stare', 'see_all_url_ref' => ['type' => 'rental_category', 'id' => $category->id], 'see_all_label' => 'Caly katalog'],
        ]]]);
        Service::factory()->itemRental()->create(['organization_id' => $this->org->id, 'rental_category_id' => null, 'name' => 'Polecany', 'slug' => 'polecany', 'is_popular' => true]);

        $this->assertMatchesRegularExpression('#<a href="/wypozyczalnia/wiertarki"[^>]*>\s*Caly katalog\s*</a>#', $this->html());

        $category->update(['is_active' => false]);

        $html = $this->html();
        $this->assertStringNotContainsString('Caly katalog', $html);
        $this->assertStringContainsString('Polecany', $html, 'the grid itself stays');
    }

    public function test_an_unknown_type_pointer_alone_renders_no_see_all_link(): void
    {
        $this->page([['type' => 'content_grid', 'data' => [
            'content_type' => 'services', 'mode' => 'query', 'columns' => '3', 'heading' => 'Siatka',
            'query' => ['only_featured' => true, 'see_all_url_ref' => ['type' => 'martian', 'id' => 4], 'see_all_label' => 'Caly katalog'],
        ]]]);
        Service::factory()->itemRental()->create(['organization_id' => $this->org->id, 'rental_category_id' => null, 'name' => 'Polecany', 'slug' => 'polecany', 'is_popular' => true]);

        $html = $this->html();

        $this->assertStringContainsString('Polecany', $html);
        $this->assertStringNotContainsString('Caly katalog', $html, 'no address and no pointer we know: no link, not a dead "#"');
    }

    public function test_an_unknown_type_pointer_with_an_address_falls_back_to_the_address(): void
    {
        $this->page([['type' => 'content_grid', 'data' => [
            'content_type' => 'services', 'mode' => 'query', 'columns' => '3', 'heading' => 'Siatka',
            'query' => ['only_featured' => true, 'see_all_url' => '/zapisany', 'see_all_url_ref' => ['type' => 'martian', 'id' => 4], 'see_all_label' => 'Caly katalog'],
        ]]]);
        Service::factory()->itemRental()->create(['organization_id' => $this->org->id, 'rental_category_id' => null, 'name' => 'Polecany', 'slug' => 'polecany', 'is_popular' => true]);

        $this->assertMatchesRegularExpression('#<a href="/zapisany"[^>]*>\s*Caly katalog\s*</a>#', $this->html());
    }

    public function test_a_pointer_only_see_all_link_renders_without_a_stored_address(): void
    {
        $category = $this->category('wiertarki');
        $this->page([['type' => 'content_grid', 'data' => [
            'content_type' => 'services', 'mode' => 'query', 'columns' => '3', 'heading' => 'Siatka',
            'query' => ['only_featured' => true, 'see_all_url_ref' => ['type' => 'rental_category', 'id' => $category->id], 'see_all_label' => 'Caly katalog'],
        ]]]);
        Service::factory()->itemRental()->create(['organization_id' => $this->org->id, 'rental_category_id' => null, 'name' => 'Polecany', 'slug' => 'polecany', 'is_popular' => true]);

        $this->assertMatchesRegularExpression('#<a href="/wypozyczalnia/wiertarki"[^>]*>\s*Caly katalog\s*</a>#', $this->html());
    }

    public function test_portfolio_and_product_pages_resolve_and_hide_their_cta_pointer(): void
    {
        $category = $this->category('wiertarki');
        $cta = fn (array $ref) => ['type' => 'cta', 'data' => [
            'heading' => 'Cta', 'button_text' => 'Przycisk cta', 'button_url' => '/stare', 'button_url_ref' => $ref, 'style' => 'primary',
        ]];

        PortfolioItem::create([
            'organization_id' => $this->org->id, 'title' => 'Realizacja', 'slug' => 'realizacja',
            'published_at' => now()->subDay(), 'content' => [$cta(['type' => 'rental_category', 'id' => $category->id])],
        ]);
        Service::factory()->create([
            'organization_id' => $this->org->id, 'slug' => 'usluga', 'is_active' => true, 'published_at' => now()->subDay(),
            'content' => [$cta(['type' => 'rental_category', 'id' => $category->id])],
        ]);

        foreach (['portfolio/realizacja', 'uslugi/usluga'] as $path) {
            $this->assertStringContainsString('href="/wypozyczalnia/wiertarki"', $this->html($path), $path);
        }

        $category->update(['is_active' => false]);

        foreach (['portfolio/realizacja', 'uslugi/usluga'] as $path) {
            $this->assertStringNotContainsString('Przycisk cta', $this->html($path), $path);
        }
    }

    public function test_the_link_queries_of_a_page_do_not_grow_with_the_number_of_buttons(): void
    {
        $category = $this->category('wiertarki');
        $buttons = fn (int $n) => array_fill(0, $n, ['text' => 'Przycisk', 'url' => '/x', 'url_ref' => ['type' => 'rental_category', 'id' => $category->id], 'style' => 'primary']);

        $count = function (int $n) use ($buttons): int {
            Page::where('slug', 'testowa')->delete();
            $this->page([['type' => 'hero', 'data' => ['title' => 'H', 'cta_buttons' => $buttons($n)]]]);
            $this->html();

            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->html();
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $this->assertSame($count(2), $count(12));
    }
}
