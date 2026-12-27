<?php

declare(strict_types=1);

namespace Tests\Feature\Cms;

use App\Enums\CategoryTileLayout;
use App\Enums\ProductCardStyle;
use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Support\Cms\SectionTone;
use App\Support\Storefront\CategoryTiles;
use App\Support\Storefront\CategoryTilesBlock;
use App\Support\Storefront\ProductTab;
use App\Support\Storefront\ProductTabsBlock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The data of the blocks "Kategorie" and "Produkty w zakładkach": what they read, what they ignore. */
class CategoryBlocksDataTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->equipmentRental()->create();
        session(['tenant_id' => $this->org->id]);
    }

    /** @param  array<string, mixed>  $state */
    private function category(array $state = [], ?Organization $org = null): RentalCategory
    {
        $name = $state['name'] ?? 'K'.Str::random(8);

        return RentalCategory::create($state + [
            'organization_id' => ($org ?? $this->org)->id,
            'name' => $name,
            'slug' => Str::slug($name),
            'is_active' => true,
        ]);
    }

    /** @param  array<string, mixed>  $state */
    private function product(RentalCategory $category, array $state = []): Service
    {
        $name = 'P '.Str::random(10);

        return Service::factory()->itemRental()->create($state + [
            'organization_id' => $category->organization_id,
            'rental_category_id' => $category->id,
            'name' => $name,
            'slug' => Str::slug($name),
            'price_per_day' => 100,
            'price_per_day_long' => null,
            'price_threshold_days' => null,
            'featured_image' => null,
            'is_active' => true,
        ]);
    }

    private function filled(string $name, int $order, int $products = 1): RentalCategory
    {
        $category = $this->category(['name' => $name, 'sort_order' => $order]);

        for ($i = 0; $i < $products; $i++) {
            $this->product($category, ['sort_order' => $i]);
        }

        return $category;
    }

    public function test_the_tile_block_works_without_any_settings(): void
    {
        $this->filled('Druga', 2);
        $this->filled('Pierwsza', 1);

        $block = CategoryTilesBlock::fromData([]);

        $this->assertSame(['Pierwsza', 'Druga'], $block->tiles->pluck('name')->all());
        $this->assertNull($block->heading);
        $this->assertSame(CategoryTileLayout::Photo, $block->layout);
        $this->assertSame(4, $block->columns);
        $this->assertTrue($block->showCount);
        $this->assertTrue($block->showPrice);
        $this->assertSame(route('rental.index'), $block->catalogueUrl);
        $this->assertSame(ProductCardStyle::Soft, $block->style);
        $this->assertSame('light', $block->tone->cardTheme);
    }

    public function test_the_settings_of_the_tile_block_are_read(): void
    {
        $this->filled('Jedna', 1);

        $block = CategoryTilesBlock::fromData([
            'heading' => ' Nasz sprzęt ', 'subheading' => 'Na dziś', 'layout' => 'overlay', 'columns' => '2',
            'show_count' => false, 'show_price' => '0', 'show_catalogue_link' => false,
            'product_card_style' => 'technical', 'background_type' => 'solid', 'background_color' => '#000000',
        ]);

        $this->assertSame(['Nasz sprzęt', 'Na dziś'], [$block->heading, $block->subheading]);
        $this->assertSame(CategoryTileLayout::Overlay, $block->layout);
        $this->assertSame(2, $block->columns);
        $this->assertFalse($block->showCount);
        $this->assertFalse($block->showPrice);
        $this->assertNull($block->catalogueUrl);
        $this->assertSame(ProductCardStyle::Technical, $block->style);
        $this->assertSame('dark', $block->tone->cardTheme);
    }

    /** @return array<string, array{mixed}> */
    public static function garbage(): array
    {
        return ['text' => ['zzz'], 'number' => [99], 'negative' => [-1], 'array' => [['a' => 'b']], 'bool' => [true], 'null' => [null]];
    }

    #[DataProvider('garbage')]
    public function test_unknown_values_fall_back_without_an_error(mixed $value): void
    {
        $this->filled('Jedna', 1, 9);

        $data = array_fill_keys([
            'heading', 'subheading', 'layout', 'columns', 'source', 'category_ids', 'show_count', 'show_price',
            'show_catalogue_link', 'product_card_style', 'service_card_variant', 'per_tab', 'sort',
            'background_type', 'background_color',
        ], $value);

        $tiles = CategoryTilesBlock::fromData($data);
        $tabs = ProductTabsBlock::fromData($data);

        $this->assertSame(CategoryTileLayout::Photo, $tiles->layout);
        $this->assertSame(4, $tiles->columns);
        $this->assertCount(1, $tiles->tiles);
        $this->assertCount(4, $tabs->tabs[0]->products);
    }

    public function test_only_the_active_categories_of_this_tenant_can_be_picked_in_the_picked_order(): void
    {
        $first = $this->filled('Pierwsza', 1);
        $second = $this->filled('Druga', 2);
        $this->filled('Trzecia', 3);
        $disabled = $this->category(['name' => 'Wyłączona', 'is_active' => false]);
        $this->product($disabled);
        $empty = $this->category(['name' => 'Pusta']);
        $other = Organization::factory()->equipmentRental()->create();
        $foreign = $this->category(['name' => 'Obca'], $other);
        $this->product($foreign);

        $forged = [
            (string) $second->id, $foreign->id, $disabled->id, 999999, 0, -1, 'abc', $second->id.'abc', null, true,
            [$first->id], $first->id, $second->id, $empty->id,
        ];
        $data = ['source' => 'picked', 'category_ids' => $forged];

        $this->assertSame(['Druga', 'Pierwsza'], CategoryTilesBlock::fromData($data)->tiles->pluck('name')->all());
        $this->assertSame(['Druga', 'Pierwsza'], array_map(fn (ProductTab $tab) => $tab->label, ProductTabsBlock::fromData($data)->tabs));
        $this->assertSame(['Druga', 'Pierwsza'], CategoryTiles::forTenant($this->org, CategoryTileLayout::Photo, $forged)->pluck('name')->all());
    }

    public function test_a_garbage_id_is_not_cast_to_a_number(): void
    {
        $category = $this->filled('Jedna', 1);

        $this->assertCount(0, CategoryTiles::forTenant($this->org, CategoryTileLayout::Photo, [$category->id.'abc', (float) $category->id + 0.5]));
    }

    public function test_the_picked_list_is_ignored_when_the_block_shows_all(): void
    {
        $this->filled('Pierwsza', 1);
        $second = $this->filled('Druga', 2);

        $block = CategoryTilesBlock::fromData(['source' => 'all', 'category_ids' => [$second->id]]);

        $this->assertCount(2, $block->tiles);
    }

    public function test_nothing_is_rendered_without_anything_to_show(): void
    {
        $this->assertNull(CategoryTilesBlock::fromData([]), 'no categories');
        $this->assertNull(ProductTabsBlock::fromData([]));

        $category = $this->category(['name' => 'Ukryte']);
        $this->product($category, ['is_active' => false]);
        $this->assertNull(CategoryTilesBlock::fromData([]), 'no visible product');
        $this->assertNull(ProductTabsBlock::fromData([]));

        $this->product($category);
        $this->assertNull(CategoryTilesBlock::fromData(['source' => 'picked', 'category_ids' => []]), 'nothing picked');
        $this->assertNull(ProductTabsBlock::fromData(['source' => 'picked']));

        $this->org->disableModule('rentals');
        $this->assertNull(CategoryTilesBlock::fromData([]), 'no rentals module');
        $this->assertNull(ProductTabsBlock::fromData([]));

        $this->org->enableModule('rentals');
        session()->forget('tenant_id');
        $this->assertNull(CategoryTilesBlock::fromData([]), 'no tenant');
        $this->assertNull(ProductTabsBlock::fromData([]));
    }

    public function test_a_tab_holds_the_first_visible_products_of_its_category_in_the_chosen_order(): void
    {
        $category = $this->category(['name' => 'Młoty']);
        foreach ([50, 10, 40, 20, 30] as $position => $price) {
            $this->product($category, ['name' => "Cena {$price}", 'slug' => "cena-{$price}", 'price_per_day' => $price, 'sort_order' => $position]);
        }
        $this->product($category, ['price_per_day' => 1, 'is_active' => false]);

        $manual = ProductTabsBlock::fromData([])->tabs[0];
        $cheapest = ProductTabsBlock::fromData(['sort' => 'price_asc'])->tabs[0];
        $dearest = ProductTabsBlock::fromData(['sort' => 'price_desc', 'per_tab' => 8])->tabs[0];
        $popular = ProductTabsBlock::fromData(['sort' => 'popular'])->tabs[0];

        $this->assertSame(['Cena 50', 'Cena 10', 'Cena 40', 'Cena 20'], $manual->products->pluck('name')->all());
        $this->assertSame(['Cena 10', 'Cena 20', 'Cena 30', 'Cena 40'], $cheapest->products->pluck('name')->all());
        $this->assertSame(['Cena 50', 'Cena 40', 'Cena 30', 'Cena 20', 'Cena 10'], $dearest->products->pluck('name')->all());
        $this->assertSame($manual->products->pluck('name')->all(), $popular->products->pluck('name')->all(), 'no demand: the manual order');
        $this->assertSame(route('rental.category', $category->slug), $manual->url);
        $this->assertTrue($manual->products->every(fn (Service $service) => $service->relationLoaded('category')));
    }

    public function test_availability_covers_every_shown_product(): void
    {
        $this->filled('Pierwsza', 1, 2);
        $this->filled('Druga', 2, 1);

        $block = ProductTabsBlock::fromData([]);
        $shown = collect($block->tabs)->flatMap(fn (ProductTab $tab) => $tab->products->pluck('id'))->all();

        $this->assertEqualsCanonicalizing($shown, array_keys($block->availability));
    }

    public function test_there_are_at_most_eight_tabs_and_empty_categories_do_not_take_a_place(): void
    {
        $this->category(['name' => 'Pusta', 'sort_order' => 0]);
        $ids = [];

        for ($i = 1; $i <= 10; $i++) {
            $ids[] = $this->filled("Kategoria {$i}", $i)->id;
        }

        $all = ProductTabsBlock::fromData([]);
        $picked = ProductTabsBlock::fromData(['source' => 'picked', 'category_ids' => array_reverse($ids)]);

        $this->assertCount(8, $all->tabs);
        $this->assertSame('Kategoria 1', $all->tabs[0]->label);
        $this->assertCount(8, $picked->tabs);
        $this->assertSame('Kategoria 10', $picked->tabs[0]->label);
    }

    public function test_the_number_of_queries_does_not_grow_with_the_number_of_categories(): void
    {
        $queries = function (): array {
            $count = function (callable $build): int {
                $this->app->forgetScopedInstances();
                DB::flushQueryLog();
                DB::enableQueryLog();
                $build();

                return count(DB::getQueryLog());
            };
            // Warm what is cached across requests (settings).
            ProductTabsBlock::fromData([]);
            CategoryTilesBlock::fromData([]);

            return [
                'tabs' => $count(fn () => ProductTabsBlock::fromData([])),
                'popular tabs' => $count(fn () => ProductTabsBlock::fromData(['sort' => 'popular'])),
                'tiles' => $count(fn () => CategoryTilesBlock::fromData([])),
            ];
        };

        $this->filled('Jedna', 1, 2);
        $one = $queries();

        for ($i = 2; $i <= 8; $i++) {
            $this->filled("Kategoria {$i}", $i, 3);
        }

        $this->assertSame($one, $queries());
    }

    /** @return array<string, array{array<string, mixed>, bool, string, bool}> */
    public static function tones(): array
    {
        return [
            'no background' => [[], false, 'light', false],
            'dark colour' => [['background_type' => 'solid', 'background_color' => '#101317'], true, 'dark', false],
            'old dark key' => [['background_color' => 'dark'], true, 'dark', false],
            'old light key' => [['background_color' => 'neutral-50'], false, 'light', false],
            'mid tone' => [['background_type' => 'solid', 'background_color' => '#3b82f6'], true, 'dark', true],
            'gradient' => [['background_type' => 'gradient'], false, 'light', true],
            'photo, dark tiles chosen' => [['background_type' => 'image', 'service_card_variant' => 'dark'], false, 'dark', true],
            'colour that is not text' => [['background_type' => 'solid', 'background_color' => ['x']], false, 'light', false],
        ];
    }

    /** @param  array<string, mixed>  $data */
    #[DataProvider('tones')]
    public function test_the_tone_of_a_section(array $data, bool $dark, string $theme, bool $surface): void
    {
        $tone = SectionTone::forBlock($data);

        $this->assertSame($dark, $tone->isDark);
        $this->assertSame($theme, $tone->cardTheme);
        $this->assertSame($surface, $tone->cardSurface);
        $this->assertSame($dark ? 'text-white' : 'text-gray-900', $tone->headingClass);
    }
}
