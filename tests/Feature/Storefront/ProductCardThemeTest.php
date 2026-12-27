<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * "Styl kart: Jasny" in the CMS grid once did nothing for a product with a photo. The colour theme of a
 * tile comes from the block, then from the section background - never from the photo.
 */
class ProductCardThemeTest extends TestCase
{
    use RefreshDatabase;

    private const PHOTO = 'services/mlot.jpg';

    /**
     * @return array<string, array{0: ?string, 1: ?string, 2: string}> stored value (null = key absent),
     *                                                                 section background, expected theme
     */
    public static function storedBlockValues(): array
    {
        return [
            'Jasny on a plain section' => ['default', null, 'light'],
            'Jasny on a dark section' => ['default', '#1f2937', 'light'],
            'Automatyczny on a plain section' => ['auto', null, 'light'],
            'Automatyczny on a dark section' => ['auto', '#1f2937', 'dark'],
            'Ciemny on a plain section' => ['dark', null, 'dark'],
            'no key on a plain section' => [null, null, 'light'],
            'no key on a dark section' => [null, '#1f2937', 'dark'],
            'unexpected value on a plain section' => ['neon', null, 'light'],
            'unexpected value on a dark section' => ['neon', '#1f2937', 'dark'],
        ];
    }

    #[DataProvider('storedBlockValues')]
    public function test_the_content_grid_theme_does_not_depend_on_the_photo(
        ?string $stored,
        ?string $background,
        string $expected,
    ): void {
        $other = $expected === 'dark' ? 'light' : 'dark';

        foreach ([self::PHOTO, null] as $photo) {
            $service = Service::factory()->itemRental()->create(['featured_image' => $photo]);

            $html = $this->renderGrid($service, $stored, $background);

            $this->assertStringContainsString("product-card--{$expected}", $html);
            $this->assertStringNotContainsString("product-card--{$other}", $html);
            // The photo is always an <img>, never a darkened background.
            $this->assertSame($photo !== null ? 1 : 0, substr_count($html, '<img'));
            $this->assertStringNotContainsString('background-image', $html);
        }
    }

    public function test_the_block_style_wins_over_the_site_default(): void
    {
        $service = Service::factory()->itemRental()->create();

        $html = $this->renderGrid($service, null, null, ['product_card_style' => 'technical']);

        $this->assertStringContainsString('product-card--technical', $html);
        $this->assertStringNotContainsString('product-card--soft', $html);
    }

    /**
     * The catalogue style has no surface of its own: a theme that differs from the section gets one.
     */
    public function test_the_frameless_style_gets_a_surface_when_its_theme_differs_from_the_section(): void
    {
        $service = Service::factory()->itemRental()->create();

        $this->assertStringContainsString('product-grid--surface', $this->renderGrid($service, 'dark', null));
        $this->assertStringContainsString('product-grid--surface', $this->renderGrid($service, 'default', '#1f2937'));
        $this->assertStringNotContainsString('product-grid--surface', $this->renderGrid($service, 'auto', '#1f2937'));
        $this->assertStringNotContainsString('product-grid--surface', $this->renderGrid($service, 'auto', null));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}> section colour, theme, own surface
     */
    public static function sectionColours(): array
    {
        return [
            'saturated blue' => ['#3b82f6', 'dark', true],
            'light mid-tone' => ['#d4d4d4', 'light', true],
            'white' => ['#ffffff', 'light', false],
            'near black' => ['#101317', 'dark', false],
            'near white' => ['#f3f4f6', 'light', false],
        ];
    }

    /**
     * The catalogue style writes straight on the section, so a colour its text cannot be read on puts a
     * surface behind it.
     */
    #[DataProvider('sectionColours')]
    public function test_the_frameless_style_gets_a_surface_on_a_coloured_section(string $colour, string $theme, bool $surface): void
    {
        $html = $this->renderGrid(Service::factory()->itemRental()->create(), 'auto', $colour, ['product_card_style' => 'catalog']);

        $this->assertStringContainsString("product-card--{$theme}", $html);
        $this->assertSame($surface, str_contains($html, 'product-grid--surface'));
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function renderGrid(Service $service, ?string $stored, ?string $background, array $extra = []): string
    {
        $data = [
            'content_type' => 'services',
            'content_items' => [$service->id],
            'columns' => '3',
        ] + $extra;

        if ($stored !== null) {
            $data['service_card_variant'] = $stored;
        }

        if ($background !== null) {
            $data['background_type'] = 'solid';
            $data['background_color'] = $background;
        }

        return Blade::render('<x-content-blocks.content-grid :data="$data" />', ['data' => $data]);
    }
}
