<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Models\Organization;
use App\Models\RentalCategory;
use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Markup of the "Kategorie" and "Produkty w zakładkach" blocks (offer phase 4B). */
class CategoryBlocksRenderTest extends TestCase
{
    use RefreshDatabase;

    private Organization $org;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('pl');
        $this->org = Organization::factory()->equipmentRental()->create();
        request()->attributes->set('tenant', $this->org);
    }

    private function category(string $name, int $products = 1): RentalCategory
    {
        $category = RentalCategory::create([
            'organization_id' => $this->org->id,
            'name' => $name,
            'slug' => Str::slug($name),
            'is_active' => true,
        ]);

        foreach (range(1, $products) as $i) {
            Service::factory()->itemRental()->create([
                'organization_id' => $this->org->id,
                'rental_category_id' => $category->id,
                'name' => "{$name} model {$i}",
                'slug' => Str::slug("{$name} model {$i}"),
                'price_per_day' => 90,
                'price_per_day_long' => null,
                'is_active' => true,
            ]);
        }

        return $category;
    }

    /** @param  array<string, mixed>  $data */
    private function render(string $block, array $data = []): string
    {
        return Blade::render('<x-content-blocks.'.$block.' :data="$data" />', ['data' => $data]);
    }

    private function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8"?><body>'.$html.'</body>');

        return new \DOMXPath($dom);
    }

    /** @return list<string> */
    private function attributes(\DOMXPath $xpath, string $query, string $attribute): array
    {
        return array_map(
            fn (\DOMElement $node): string => $node->getAttribute($attribute),
            iterator_to_array($xpath->query($query), false),
        );
    }

    public function test_neither_block_prints_anything_without_products(): void
    {
        $this->assertSame('', trim($this->render('category-tiles', ['heading' => 'Kategorie'])));
        $this->assertSame('', trim($this->render('product-tabs', ['heading' => 'Produkty'])));
    }

    public function test_category_tiles_print_a_heading_the_tiles_and_the_catalogue_link(): void
    {
        $category = $this->category('Koparki', 2);

        $html = $this->render('category-tiles', ['heading' => 'Kategorie', 'subheading' => 'Wybierz sprzęt']);
        $xpath = $this->xpath($html);

        $this->assertSame(1, $xpath->query('//h2[normalize-space()="Kategorie"]')->length);
        $this->assertSame(1, $xpath->query('//h3//a[@href="'.route('rental.category', $category->slug).'"]')->length);
        $this->assertStringContainsString('Wybierz sprzęt', $html);
        $this->assertStringContainsString('2 produkty', $html);
        $this->assertSame(1, $xpath->query('//a[@href="'.route('rental.index').'"][normalize-space()="Zobacz całą wypożyczalnię"]')->length);
    }

    public function test_without_a_block_heading_the_tiles_are_second_level(): void
    {
        $this->category('Koparki');

        $xpath = $this->xpath($this->render('category-tiles', ['show_catalogue_link' => false]));

        $this->assertSame(1, $xpath->query('//h2[contains(@class, "product-card__title")]')->length);
        $this->assertSame(0, $xpath->query('//a[@href="'.route('rental.index').'"]')->length);
    }

    /** @return array<string, array{0: string}> */
    public static function layouts(): array
    {
        return ['photo' => ['photo'], 'overlay' => ['overlay'], 'icon' => ['icon']];
    }

    #[DataProvider('layouts')]
    public function test_the_count_and_the_price_can_be_switched_off(string $layout): void
    {
        $this->category('Koparki', 2);
        $data = ['layout' => $layout, 'show_catalogue_link' => false];

        $on = $this->render('category-tiles', $data);
        $this->assertStringContainsString('2 produkty', $on);
        $this->assertStringContainsString('product-card__amount', $on);

        $off = $this->render('category-tiles', $data + ['show_count' => false, 'show_price' => false]);
        $this->assertStringNotContainsString('2 produkty', $off);
        $this->assertStringNotContainsString('W naszej ofercie', $off);
        $this->assertStringNotContainsString('product-card__amount', $off);
        // CSS removes the padding of an EMPTY price box: no whitespace inside it.
        $this->assertStringNotContainsString('<div class="product-card__price"> ', $off);
        if ($layout !== 'overlay') {
            $this->assertStringContainsString('<div class="product-card__price"></div>', $off);
        }
    }

    public function test_a_dark_section_gives_white_headings_and_dark_tiles_and_tabs(): void
    {
        $this->category('Koparki');
        $this->category('Młoty');
        $dark = ['heading' => 'Oferta', 'background_type' => 'solid', 'background_color' => '#111827'];

        foreach (['category-tiles', 'product-tabs'] as $block) {
            $html = $this->render($block, $dark);
            $heading = $this->xpath($html)->query('//h2')->item(0);
            $this->assertStringContainsString('text-white', $heading->getAttribute('class'), $block);
            $this->assertStringContainsString('product-card--dark', $html, $block);
            $this->assertStringNotContainsString('product-card--light', $html, $block);
        }

        $this->assertStringContainsString('product-tabs--dark', $this->render('product-tabs', $dark));
        $this->assertStringNotContainsString('product-tabs--dark', $this->render('product-tabs'));
    }

    public function test_the_see_all_link_gets_its_own_fill_on_a_gradient_or_photo(): void
    {
        $category = $this->category('Koparki');
        $class = fn (string $block, array $data, string $url): string => $this->xpath($this->render($block, $data))
            ->query('//a[@href="'.$url.'"][contains(@class, "rounded-full")]')->item(0)->getAttribute('class');

        foreach (['category-tiles' => route('rental.index'), 'product-tabs' => route('rental.category', $category->slug)] as $block => $url) {
            $this->assertStringContainsString('bg-white', $class($block, ['background_type' => 'gradient'], $url), $block);
            $this->assertStringNotContainsString('bg-white ', $class($block, [], $url).' ', $block);
        }
    }

    public function test_on_a_dark_gradient_or_a_darkened_photo_the_text_is_white(): void
    {
        $this->category('Koparki');
        $this->category('Młoty');

        foreach ([
            ['background_type' => 'gradient', 'gradient_from' => '#111827', 'gradient_to' => '#1e3a8a'],
            ['background_type' => 'image', 'background_image' => 'bg/a.jpg', 'background_overlay' => true, 'overlay_opacity' => '60'],
        ] as $background) {
            foreach (['category-tiles', 'product-tabs'] as $block) {
                $html = $this->render($block, ['heading' => 'Oferta', 'subheading' => 'Na dziś'] + $background);
                $xpath = $this->xpath($html);

                $this->assertStringContainsString('text-white', $xpath->query('//h2')->item(0)->getAttribute('class'), $block);
                $this->assertStringContainsString('text-white', $xpath->query('//p[normalize-space()="Na dziś"]')->item(0)->getAttribute('class'), $block);
                $this->assertStringContainsString('border-white/40', $html, $block);
                $this->assertStringNotContainsString('bg-white px-4', $html, $block);
            }
            $this->assertStringContainsString('product-tabs--dark', $this->render('product-tabs', $background));
        }
    }

    /** The panel's default gradient: neither white nor grey text reaches 4.5:1 across it. */
    public function test_on_a_mixed_background_the_headings_get_their_own_surface(): void
    {
        $this->category('Koparki');
        $this->category('Młoty');
        $data = ['heading' => 'Oferta', 'background_type' => 'gradient'];

        foreach (['category-tiles', 'product-tabs'] as $block) {
            $xpath = $this->xpath($this->render($block, $data));
            $heading = $xpath->query('//h2')->item(0);

            $this->assertStringContainsString('text-gray-900', $heading->getAttribute('class'), $block);
            $this->assertStringContainsString('bg-white', $heading->parentNode->getAttribute('class'), $block);
        }

        $panels = $this->attributes($this->xpath($this->render('product-tabs', $data)), '//div[@class="product-tabs__panel"]/h3', 'class');
        $this->assertCount(2, $panels);
        $this->assertStringContainsString('product-tabs__heading--surface', $panels[0]);
    }

    /** `category-section` is what spans the screen on a phone inside a padded page layout. */
    public function test_only_the_category_blocks_mark_their_section_to_span_the_screen(): void
    {
        $this->category('Koparki');

        foreach (['category-tiles', 'product-tabs'] as $block) {
            $xpath = $this->xpath($this->render($block, ['css_classes' => 'own-class']));

            $this->assertSame('relative py-16 own-class category-section', $xpath->query('//section')->item(0)->getAttribute('class'), $block);
        }

        $html = $this->render('feature-list', ['features' => [['title' => 'Dowóz']]]);
        $this->assertSame('relative py-16', $this->xpath($html)->query('//section')->item(0)->getAttribute('class'));
    }

    public function test_tabs_point_at_their_panels_and_one_of_them_is_a_tab_stop(): void
    {
        $this->category('Koparki', 2);
        $this->category('Młoty');

        $xpath = $this->xpath($this->render('product-tabs', ['heading' => 'Produkty']));

        $this->assertSame(['Kategorie produktów'], $this->attributes($xpath, '//*[@role="tablist"]', 'aria-label'));
        $tabs = '//*[@role="tablist"]/button[@role="tab"][@type="button"]';
        $this->assertSame($this->attributes($xpath, '//div[@class="product-tabs__panel"]', 'id'), $this->attributes($xpath, $tabs, 'aria-controls'));
        $this->assertSame(['true', 'false'], $this->attributes($xpath, $tabs, 'aria-selected'));
        $this->assertSame(['0', '-1'], $this->attributes($xpath, $tabs, 'tabindex'));
    }

    /** Without JavaScript the server's markup is the page: nothing is hidden and every product is a link. */
    public function test_the_markup_is_a_complete_titled_list_on_its_own(): void
    {
        $first = $this->category('Koparki', 2);
        $second = $this->category('Młoty');

        $html = $this->render('product-tabs', ['heading' => 'Produkty']);
        $xpath = $this->xpath($html);

        $this->assertSame(0, $xpath->query('//*[@hidden]')->length);
        $this->assertSame(0, $xpath->query('//*[@role="tabpanel"]')->length, 'the script adds it');
        $this->assertStringNotContainsString('data-animate', $html);
        $this->assertSame(['Koparki', 'Młoty'], array_map(
            fn (\DOMElement $node): string => trim($node->textContent),
            iterator_to_array($xpath->query('//div[@class="product-tabs__panel"]/h3'), false),
        ));
        $this->assertSame(3, $xpath->query('//h4//a[@class="product-card__link"]')->length);
        $this->assertSame(2, $xpath->query('//div[contains(@class, "product-grid--slider")]')->length);

        // Each panel ends with the link to its category.
        foreach ([$first, $second] as $i => $category) {
            $last = $xpath->query('(//div[@class="product-tabs__panel"])['.($i + 1).']//a[last()]');
            $link = $last->item($last->length - 1);
            $this->assertSame(route('rental.category', $category->slug), $link->getAttribute('href'));
            $this->assertSame('Zobacz wszystkie: '.$category->name, trim($link->textContent));
        }
    }

    public function test_one_category_has_no_tab_bar(): void
    {
        $this->category('Koparki');

        $html = $this->render('product-tabs');
        $xpath = $this->xpath($html);

        $this->assertStringNotContainsString('tablist', $html);
        $this->assertStringNotContainsString('data-product-tabs', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertSame(1, $xpath->query('//h2[normalize-space()="Koparki"]')->length);
        $this->assertSame(1, $xpath->query('//h3//a[@class="product-card__link"]')->length);
    }

    public function test_two_blocks_on_one_page_share_no_id(): void
    {
        $this->category('Koparki');
        $this->category('Młoty');

        $xpath = $this->xpath($this->render('product-tabs').$this->render('product-tabs'));

        $ids = $this->attributes($xpath, '//*[starts-with(@id, "product-tabs-")]', 'id');
        $this->assertCount(8, $ids);
        $this->assertSame($ids, array_values(array_unique($ids)));
    }

    public function test_a_full_width_section_does_not_bleed_past_the_page(): void
    {
        $this->category('Koparki');

        $this->assertStringContainsString('product-tabs--flush', $this->render('product-tabs', ['full_width' => true]));
        $this->assertStringNotContainsString('product-tabs--flush', $this->render('product-tabs'));
    }

    public function test_only_the_tabs_block_asks_for_the_slider(): void
    {
        $this->category('Koparki');

        $this->assertStringNotContainsString('product-grid--slider', $this->render('category-tiles'));
    }
}
