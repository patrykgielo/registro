<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Enums\CategoryTileLayout;
use App\Enums\ProductCardStyle;
use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Support\Storefront\CategoryTileData;
use App\Support\Storefront\CategoryTiles;
use App\Support\Storefront\ProductCardData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** The data of the rental category tiles (offer phase 4B). */
class CategoryTilesTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::factory()->equipmentRental()->create();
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
    private function product(?RentalCategory $category, array $state = []): Service
    {
        $name = 'P '.Str::random(10);

        return Service::factory()->itemRental()->create($state + [
            'organization_id' => $category?->organization_id ?? $this->org->id,
            'rental_category_id' => $category?->id,
            'name' => $name,
            'slug' => Str::slug($name),
            'price_per_day' => 100,
            'price_per_day_long' => null,
            'price_threshold_days' => null,
            'featured_image' => null,
            'is_active' => true,
        ]);
    }

    /** @return array<int, CategoryTileData> keyed by category id */
    private function tiles(CategoryTileLayout $layout = CategoryTileLayout::Photo): array
    {
        return CategoryTiles::forTenant($this->org, $layout)->keyBy('id')->all();
    }

    private function money(string $amount): string
    {
        return $amount."\u{00A0}zł";
    }

    public function test_the_price_is_the_lowest_shown_one_among_visible_products(): void
    {
        app()->setLocale('pl');
        $category = $this->category();
        $this->product($category, ['price_per_day' => 130]);
        $this->product($category, ['price_per_day' => 90]);
        // None of these may lower "from": on request, zero, none, deactivated.
        $this->product($category, ['price_per_day' => 10, 'price_on_request' => true]);
        $this->product($category, ['price_per_day' => 0]);
        $this->product($category, ['price_per_day' => null]);
        $this->product($category, ['price_per_day' => 5, 'is_active' => false]);

        $tile = $this->tiles()[$category->id];

        $this->assertSame($this->money('90'), $tile->minPrice);
        $this->assertSame(5, $tile->count, 'visible products, whatever their price');
    }

    public function test_a_category_with_no_priced_product_has_no_price(): void
    {
        $category = $this->category();
        $this->product($category, ['price_per_day' => 0]);
        $this->product($category, ['price_per_day' => 50, 'price_on_request' => true]);

        $this->assertNull($this->tiles()[$category->id]->minPrice);
    }

    /** The SQL aggregate and the product card must name the same amount. */
    public function test_the_price_matches_the_product_card_headline(): void
    {
        $cases = [
            'long rate from day one' => ['price_per_day' => 100, 'price_per_day_long' => 70, 'price_threshold_days' => 1],
            'long rate later' => ['price_per_day' => 100, 'price_per_day_long' => 70, 'price_threshold_days' => 3],
            'long rate dearer' => ['price_per_day' => 100, 'price_per_day_long' => 120, 'price_threshold_days' => 1],
            'long rate zero' => ['price_per_day' => 100, 'price_per_day_long' => 0, 'price_threshold_days' => 1],
            'no threshold' => ['price_per_day' => 100, 'price_per_day_long' => 70, 'price_threshold_days' => 0],
            'long rate without a day rate' => ['price_per_day' => 0, 'price_per_day_long' => 70, 'price_threshold_days' => 1],
            'grosze' => ['price_per_day' => 99.5],
            'on request' => ['price_per_day' => 100, 'price_on_request' => true],
        ];

        $expected = [];
        foreach ($cases as $label => $state) {
            $category = $this->category(['name' => $label]);
            $product = $this->product($category, $state);
            $expected[$category->id] = [$label, ProductCardData::fromService($product->fresh(), ProductCardStyle::Soft)->priceAmount];
        }

        $tiles = $this->tiles();

        foreach ($expected as $id => [$label, $amount]) {
            $this->assertSame($amount, $tiles[$id]->minPrice, $label);
        }
    }

    public function test_empty_and_inactive_categories_are_left_out_and_the_panel_order_is_kept(): void
    {
        $second = $this->category(['name' => 'Druga', 'sort_order' => 2]);
        $first = $this->category(['name' => 'Pierwsza', 'sort_order' => 1]);
        $empty = $this->category(['name' => 'Pusta']);
        $hiddenOnly = $this->category(['name' => 'Ukryte']);
        $inactive = $this->category(['name' => 'Wyłączona', 'is_active' => false]);
        $this->product($second);
        $this->product($first);
        $this->product($hiddenOnly, ['is_active' => false]);
        $this->product($inactive);

        $names = CategoryTiles::forTenant($this->org)->pluck('name')->all();

        $this->assertSame(['Pierwsza', 'Druga'], $names);
        $this->assertNotContains($empty->name, $names);
    }

    public function test_another_tenants_categories_and_products_never_count(): void
    {
        app()->setLocale('pl');
        $other = Organization::factory()->equipmentRental()->create();
        $theirs = $this->category(['name' => 'Cudza'], $other);
        $this->product($theirs);

        $mine = $this->category(['name' => 'Moja']);
        $this->product($mine, ['price_per_day' => 100]);
        // A foreign row pointing at my category (the model forbids it; a raw write must still not show).
        $foreign = $this->product($theirs, ['price_per_day' => 1, 'featured_image' => 'services/featured/cudze.jpg']);
        DB::table('services')->where('id', $foreign->id)->update(['rental_category_id' => $mine->id]);
        // And a row of mine pointing at their category: their category must not become my tile.
        $stray = $this->product($mine, ['price_per_day' => 100, 'is_active' => false]);
        DB::table('services')->where('id', $stray->id)->update(['rental_category_id' => $theirs->id, 'is_active' => true]);

        $tiles = CategoryTiles::forTenant($this->org);
        $this->assertSame(1, CategoryTiles::count($this->org));

        $this->assertSame(['Moja'], $tiles->pluck('name')->all());
        $this->assertSame(1, $tiles->first()->count);
        $this->assertSame($this->money('100'), $tiles->first()->minPrice);
        $this->assertNull($tiles->first()->photoUrl);
    }

    public function test_without_a_tenant_there_is_nothing(): void
    {
        $this->product($this->category());

        $this->assertCount(0, CategoryTiles::forTenant(null));
    }

    public function test_the_photo_is_the_categorys_own_then_the_first_visible_products_then_none(): void
    {
        $own = $this->category(['name' => 'Własne']);
        DB::table('rental_categories')->where('id', $own->id)->update(['image' => 'categories/wlasne.jpg', 'image_is_cutout' => true]);
        $this->product($own, ['featured_image' => 'services/featured/produkt.jpg']);

        $borrowed = $this->category(['name' => 'Pożyczone']);
        $this->product($borrowed, ['sort_order' => 1, 'featured_image' => 'services/featured/ukryte.jpg', 'is_active' => false]);
        $this->product($borrowed, ['sort_order' => 2]);
        $this->product($borrowed, ['sort_order' => 4, 'featured_image' => 'services/featured/drugie.jpg']);
        $winner = $this->product($borrowed, ['sort_order' => 3]);
        DB::table('services')->where('id', $winner->id)->update(['featured_image' => 'services/featured/pierwsze.jpg', 'featured_image_is_cutout' => true]);

        $none = $this->category(['name' => 'Bez zdjęcia']);
        $this->product($none);

        $tiles = $this->tiles();

        $this->assertStringEndsWith('storage/categories/wlasne.jpg', $tiles[$own->id]->photoUrl);
        $this->assertTrue($tiles[$own->id]->photoIsCutout);
        $this->assertStringEndsWith('storage/services/featured/pierwsze.jpg', $tiles[$borrowed->id]->photoUrl);
        $this->assertTrue($tiles[$borrowed->id]->photoIsCutout);
        $this->assertNull($tiles[$none->id]->photoUrl);
        $this->assertFalse($tiles[$none->id]->photoIsCutout);
    }

    public function test_the_icon_layout_has_no_photos(): void
    {
        $category = $this->category();
        DB::table('rental_categories')->where('id', $category->id)->update(['image' => 'categories/a.jpg']);
        $this->product($category, ['featured_image' => 'services/featured/b.jpg']);

        $this->assertNull($this->tiles(CategoryTileLayout::Icon)[$category->id]->photoUrl);
    }

    public function test_a_mangled_icon_name_is_shown_and_an_unknown_one_gives_the_archive_box(): void
    {
        $expected = [];
        foreach (['wrench' => 'wrench', 'arrowpointing-in' => 'arrows-pointing-in', 'videcamera' => 'video-camera', 'nie-ma-takiej' => 'archive-box', '../../x' => 'archive-box', '' => 'archive-box'] as $stored => $shown) {
            $category = $this->category(['name' => 'I '.Str::random(6), 'icon' => $stored ?: null]);
            $this->product($category);
            $expected[$category->id] = 'heroicon-o-'.$shown;
        }

        foreach ($this->tiles() as $id => $tile) {
            $this->assertSame($expected[$id], $tile->iconComponent);
        }
    }

    public function test_the_number_of_queries_does_not_grow_with_the_categories(): void
    {
        $add = function (int $count): void {
            for ($i = 0; $i < $count; $i++) {
                $this->product($this->category(), ['featured_image' => 'services/featured/x.jpg']);
            }
        };
        $queries = function (CategoryTileLayout $layout): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            CategoryTiles::forTenant($this->org, $layout);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $add(2);
        $few = $queries(CategoryTileLayout::Photo);
        $add(6);

        $this->assertSame(3, $few);
        $this->assertSame(3, $queries(CategoryTileLayout::Photo));
        $this->assertSame(2, $queries(CategoryTileLayout::Icon), 'the icon layout asks for no photos');
    }

    public function test_the_photo_query_returns_one_row_per_category(): void
    {
        foreach (['Pierwsza', 'Druga'] as $name) {
            $category = $this->category(['name' => $name]);
            foreach (range(1, 4) as $i) {
                $this->product($category, ['sort_order' => $i, 'featured_image' => "services/featured/{$i}.jpg"]);
            }
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        CategoryTiles::forTenant($this->org);
        DB::disableQueryLog();
        $photoQueries = array_values(array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'photo_rank')));

        $this->assertCount(1, $photoQueries);
        $this->assertCount(2, DB::select($photoQueries[0]['query'], $photoQueries[0]['bindings']));
    }

    public function test_the_count_alone_matches_the_tiles(): void
    {
        $this->product($this->category(['name' => 'Z produktem']));
        $this->category(['name' => 'Pusta']);
        $this->product($this->category(['name' => 'Ukryte']), ['is_active' => false]);
        $this->product($this->category(['name' => 'Wyłączona', 'is_active' => false]));
        $other = Organization::factory()->equipmentRental()->create();
        $this->product($this->category(['name' => 'Cudza'], $other));

        $this->assertSame(1, CategoryTiles::count($this->org));
        $this->assertCount(1, CategoryTiles::forTenant($this->org));
        $this->assertSame(0, CategoryTiles::count(null));
    }

    public function test_the_cut_out_flag_follows_the_category_photo(): void
    {
        Storage::fake('public');
        $image = imagecreatetruecolor(120, 90);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
        ob_start();
        imagepng($image);
        Storage::disk('public')->put('categories/biale.png', (string) ob_get_clean());

        $category = $this->category(['image' => 'categories/biale.png']);
        $this->assertTrue($category->fresh()->image_is_cutout);

        $category->update(['image' => null]);
        $this->assertNull($category->fresh()->image_is_cutout);
    }

    public function test_a_time_slot_service_in_a_category_changes_neither_count_nor_price(): void
    {
        app()->setLocale('pl');
        $category = $this->category();
        $this->product($category, ['price_per_day' => 100]);
        $only = $this->category(['name' => 'Same usługi']);

        foreach ([$category, $only] as $in) {
            $service = Service::factory()->create(['organization_id' => $this->org->id]);
            DB::table('services')->where('id', $service->id)->update([
                'rental_category_id' => $in->id, 'is_active' => true,
                'published_at' => now()->subDay(), 'price_per_day' => 1,
            ]);
        }

        $tiles = CategoryTiles::forTenant($this->org);

        $this->assertSame([$category->id], $tiles->pluck('id')->all());
        $this->assertSame(1, $tiles->first()->count);
        $this->assertSame($this->money('100'), $tiles->first()->minPrice);
        $this->assertSame(1, CategoryTiles::count($this->org));
    }
}
