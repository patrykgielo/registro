<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Enums\PageLayout;
use App\Models\Organization;
use App\Models\Page;
use App\Models\PortfolioItem;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The column count a block stores must come out as ONE responsive grid, in every view that renders it:
 *  - 1 column on phones, 2 from md, N from lg (a "4 columns" gallery is not four 80px thumbnails on a phone);
 *  - the saved value may be int 4 (what a Filament Select really stores) or '4' — both mean four columns.
 *
 * `feature_list` used to compare the raw value against strings, so a stored int 4 fell through to three columns.
 */
class ColumnsGridRenderTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'http://demo.registro.local';

    private const FOUR = 'grid-cols-1 md:grid-cols-2 lg:grid-cols-4';

    /** @return array<string, array{0: mixed}> */
    public static function fourColumns(): array
    {
        return [
            'int, as the panel stores it' => [4],
            'string' => ['4'],
        ];
    }

    /** @return array<int, array{title: string, description: string, icon: string}> */
    private function features(): array
    {
        return [
            ['title' => 'Szybko', 'description' => 'Opis pierwszy', 'icon' => 'bolt'],
            ['title' => 'Bezpiecznie', 'description' => 'Opis drugi', 'icon' => 'shield-check'],
            ['title' => 'Tanio', 'description' => 'Opis trzeci', 'icon' => 'banknotes'],
            ['title' => 'Blisko', 'description' => 'Opis czwarty', 'icon' => 'map-pin'],
        ];
    }

    /** The class a column-less gallery grid would have had before: a bare, variant-less `grid-cols-N`. */
    private function assertNoBareGridCols(string $html): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '/(?<![:\w-])grid-cols-[234](?![\w-])/',
            $html,
            'a column count without a breakpoint variant would put N columns on a phone',
        );
    }

    // ---------------------------------------------------------------------------------------------
    // feature_list — the reported regression
    // ---------------------------------------------------------------------------------------------

    #[DataProvider('fourColumns')]
    public function test_feature_list_renders_four_columns_from_lg_for_int_and_string(mixed $stored): void
    {
        $html = (string) $this->blade('<x-content-blocks.feature-list :data="$data" />', [
            'data' => ['columns' => $stored, 'layout' => 'grid', 'features' => $this->features()],
        ]);

        $this->assertStringContainsString(self::FOUR.' gap-8', $html);
        $this->assertStringNotContainsString('lg:grid-cols-3', $html);
        $this->assertNoBareGridCols($html);
    }

    public function test_feature_list_without_columns_falls_back_to_three(): void
    {
        $html = (string) $this->blade('<x-content-blocks.feature-list :data="$data" />', [
            'data' => ['layout' => 'grid', 'features' => $this->features()],
        ]);

        $this->assertStringContainsString('grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-8', $html);
    }

    public function test_feature_list_with_two_columns_stops_at_md(): void
    {
        $html = (string) $this->blade('<x-content-blocks.feature-list :data="$data" />', [
            'data' => ['columns' => 2, 'layout' => 'grid', 'features' => $this->features()],
        ]);

        $this->assertStringContainsString('grid-cols-1 md:grid-cols-2 gap-8', $html);
        $this->assertStringNotContainsString('lg:grid-cols-', $html);
    }

    // ---------------------------------------------------------------------------------------------
    // gallery — three views, same component
    // ---------------------------------------------------------------------------------------------

    /** @return array{type: string, data: array<string, mixed>} */
    private function galleryBlock(mixed $columns): array
    {
        return ['type' => 'gallery', 'data' => ['columns' => $columns, 'images' => ['galleries/a.jpg', 'galleries/b.jpg']]];
    }

    #[DataProvider('fourColumns')]
    public function test_the_cms_builder_blocks_gallery_is_responsive(mixed $stored): void
    {
        $html = (string) $this->blade('<x-cms.partials.builder-blocks :blocks="$blocks" />', [
            'blocks' => [$this->galleryBlock($stored)],
        ]);

        $this->assertStringContainsString(self::FOUR.' gap-4', $html);
        $this->assertNoBareGridCols($html);
    }

    #[DataProvider('fourColumns')]
    public function test_the_content_block_partial_gallery_is_responsive(mixed $stored): void
    {
        $html = view('partials.content-block', ['block' => $this->galleryBlock($stored)])->render();

        $this->assertStringContainsString(self::FOUR.' gap-4', $html);
        $this->assertNoBareGridCols($html);
    }

    #[DataProvider('fourColumns')]
    public function test_the_portfolio_page_gallery_block_is_responsive(mixed $stored): void
    {
        config(['app.domain' => 'registro.local']);
        $org = Organization::create([
            'name' => 'Demo Rental',
            'slug' => 'demo',
            'booking_type' => 'item_rental',
            'owner_id' => User::factory()->create()->id,
        ]);
        PortfolioItem::create([
            'organization_id' => $org->id,
            'title' => 'Realizacja z galerią',
            'slug' => 'realizacja-z-galeria',
            'body' => '<p>Opis</p>',
            'published_at' => now()->subDay(),
            'content' => [$this->galleryBlock($stored)],
        ]);

        $html = $this->get(self::HOST.'/portfolio/realizacja-z-galeria')->assertOk()->getContent();

        $this->assertStringContainsString(self::FOUR.' gap-4', $html);
        $this->assertStringNotContainsString('grid grid-cols-4 gap-4', $html);
    }

    public function test_a_gallery_without_columns_is_three_wide_from_lg_and_one_on_a_phone(): void
    {
        $block = $this->galleryBlock(null);
        unset($block['data']['columns']);

        $html = view('partials.content-block', ['block' => $block])->render();

        $this->assertStringContainsString('grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4', $html);
    }

    // ---------------------------------------------------------------------------------------------
    // content_grid — products through x-product-grid, the other types through x-cms.columns-grid
    // ---------------------------------------------------------------------------------------------

    #[DataProvider('fourColumns')]
    public function test_content_grid_renders_four_columns_for_int_and_string(mixed $stored): void
    {
        config(['app.domain' => 'registro.local']);
        $org = Organization::create([
            'name' => 'Demo Rental',
            'slug' => 'demo',
            'booking_type' => 'item_rental',
            'owner_id' => User::factory()->create()->id,
        ]);
        $service = Service::factory()->itemRental()->create([
            'organization_id' => $org->id,
            'name' => 'Wiertarka Alfa',
            'slug' => 'wiertarka-alfa',
        ]);
        Page::create([
            'organization_id' => $org->id,
            'title' => 'Strona testowa',
            'slug' => 'strona-testowa',
            'body' => 'Body',
            'layout' => PageLayout::DEFAULT,
            'published_at' => now()->subDay(),
            'content' => [[
                'type' => 'content_grid',
                'data' => ['content_type' => 'services', 'content_items' => [$service->id], 'columns' => $stored],
            ]],
        ]);

        // php-fpm builds a fresh container per request; the test app is reused.
        $this->app->forgetScopedInstances();
        $html = $this->get(self::HOST.'/strona-testowa')->assertOk()->getContent();

        // Four is the maximum; the count itself follows the grid's width (resources/css/product-card.css).
        $this->assertStringContainsString('product-grid--cols-4', $html);
        $this->assertStringNotContainsString('product-grid--cols-3', $html);
        $this->assertNoBareGridCols($html);
    }

    #[DataProvider('fourColumns')]
    public function test_content_grid_of_other_content_renders_four_columns_for_int_and_string(mixed $stored): void
    {
        $item = PortfolioItem::create([
            'title' => 'Realizacja',
            'slug' => 'realizacja',
            'body' => '<p>Opis</p>',
            'published_at' => now()->subDay(),
        ]);

        $html = (string) $this->blade('<x-content-blocks.content-grid :data="$data" />', [
            'data' => ['content_type' => 'portfolio', 'content_items' => [$item->id], 'columns' => $stored],
        ]);

        $this->assertStringContainsString(self::FOUR.' gap-8', $html);
        $this->assertNoBareGridCols($html);
    }

    // ---------------------------------------------------------------------------------------------
    // the component itself
    // ---------------------------------------------------------------------------------------------

    public function test_the_component_whitelists_gap_and_passes_attributes_through(): void
    {
        $html = (string) $this->blade('<x-cms.columns-grid columns="2" gap="4" class="mb-4" data-x="y">a</x-cms.columns-grid>');

        $this->assertStringContainsString('grid-cols-1 md:grid-cols-2 gap-4', $html);
        $this->assertStringContainsString('mb-4', $html);
        $this->assertStringContainsString('data-x="y"', $html);

        $unknown = (string) $this->blade('<x-cms.columns-grid columns="9" gap="999">a</x-cms.columns-grid>');
        $this->assertStringContainsString('lg:grid-cols-3 gap-8', $unknown);
        $this->assertStringNotContainsString('999', $unknown);
    }
}
