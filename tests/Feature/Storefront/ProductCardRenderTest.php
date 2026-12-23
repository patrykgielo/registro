<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Enums\ProductCardStyle;
use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Markup contract of x-product-grid + x-product-card: one link per tile, photo with alt, nothing but the
 * product page as a target, the stock chip rules and the neutral placeholder.
 */
class ProductCardRenderTest extends TestCase
{
    use RefreshDatabase;

    private const PHOTO = 'services/mlot.jpg';

    /**
     * @return array<string, array{0: ProductCardStyle, 1: string}>
     */
    public static function stylesAndThemes(): array
    {
        $rows = [];

        foreach (ProductCardStyle::cases() as $style) {
            foreach (['light', 'dark'] as $theme) {
                $rows["{$style->value} {$theme}"] = [$style, $theme];
            }
        }

        return $rows;
    }

    #[DataProvider('stylesAndThemes')]
    public function test_every_style_and_theme_renders_one_link_to_the_product(ProductCardStyle $style, string $theme): void
    {
        $service = $this->rental(['name' => 'Młot udarowy', 'brand' => null, 'featured_image' => self::PHOTO, 'price_per_day' => 130]);

        $html = $this->renderCard($service, $style, $theme);

        $this->assertStringContainsString("product-card--{$style->value}", $html);
        $this->assertStringContainsString("product-card--{$theme}", $html);
        $this->assertStringContainsString('product-card--linked', $html);
        // The technical style shows the arrow instead of the button text.
        $this->assertStringContainsString('class="product-card__arrow"', $html);
        $this->assertSame(1, preg_match_all('/<a[\s>]/', $html), 'exactly one link per tile');
        $this->assertStringContainsString('href="'.$service->publicUrl().'"', $html);
        $this->assertStringContainsString('Młot udarowy', $html);
        $this->assertStringContainsString('130', $html);
        $this->assertStringContainsString('src="'.asset('storage/'.self::PHOTO).'"', $html);
        $this->assertStringContainsString('alt="Młot udarowy"', $html);
        $this->assertStringContainsString('loading="lazy"', $html);
        $this->assertStringContainsString('decoding="async"', $html);
        $this->assertStringContainsString('Zobacz szczegóły', $html);
        $this->assertStringContainsString('class="product-card__button" aria-hidden="true"', $html);
        $this->assertNoOtherTarget($html);
    }

    #[DataProvider('stylesAndThemes')]
    public function test_the_product_name_is_escaped(ProductCardStyle $style, string $theme): void
    {
        $service = $this->rental(['name' => 'Młot "Hilti" <script>alert(1)</script>', 'brand' => null, 'featured_image' => self::PHOTO]);

        $html = $this->renderCard($service, $style, $theme);

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('alt="Młot &quot;Hilti&quot; &lt;script&gt;alert(1)&lt;/script&gt;"', $html);
    }

    public function test_an_unlinked_tile_has_no_anchor_and_no_button(): void
    {
        $html = Blade::render(
            '<x-product-card :service="$service" :linked="false" />',
            ['service' => $this->rental()]
        );

        $this->assertSame(0, preg_match_all('/<a[\s>]/', $html));
        $this->assertStringNotContainsString('product-card__button', $html);
        $this->assertStringNotContainsString('product-card__arrow', $html);
        $this->assertStringNotContainsString('product-card--linked', $html);
    }

    public function test_a_product_without_a_photo_gets_the_neutral_placeholder(): void
    {
        $html = $this->renderCard($this->rental(['featured_image' => null, 'icon' => null]), ProductCardStyle::Soft, 'light');

        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('product-card__photo--empty', $html);
        $this->assertStringContainsString('class="product-card__placeholder" aria-hidden="true"', $html);
        // `primary-*` classes compile to nothing in this theme and once left an invisible icon.
        $this->assertStringNotContainsString('primary-', $html);
    }

    public function test_a_photo_on_a_white_background_is_marked_as_a_cutout(): void
    {
        $service = $this->rental(['featured_image' => self::PHOTO]);
        $service->featured_image_is_cutout = true;

        $this->assertStringContainsString('product-card__photo--cutout', $this->renderCard($service, ProductCardStyle::Soft, 'light'));

        $service->featured_image_is_cutout = null;

        $this->assertStringNotContainsString('product-card__photo--cutout', $this->renderCard($service, ProductCardStyle::Soft, 'light'));
    }

    /**
     * @return array<string, array{0: ?int, 1: bool, 2: ?string}> quantity, branch selected, chip text
     */
    public static function stockChips(): array
    {
        return [
            'none left, no branch' => [0, false, 'Obecnie niedostępne'],
            'none left, branch' => [0, true, 'Obecnie niedostępne'],
            'in stock, branch' => [3, true, 'Dostępne: 3 szt.'],
            'in stock, no branch' => [3, false, null],
            'unknown, branch' => [null, true, null],
        ];
    }

    #[DataProvider('stockChips')]
    public function test_the_stock_chip(?int $quantity, bool $branchSelected, ?string $expected): void
    {
        $html = Blade::render(
            '<x-product-card :service="$service" :available-quantity="$quantity" :show-quantity="$branchSelected" />',
            ['service' => $this->rental(), 'quantity' => $quantity, 'branchSelected' => $branchSelected]
        );

        if ($expected === null) {
            $this->assertStringNotContainsString('product-card__stock', $html);
            $this->assertStringNotContainsString('Dostępne:', $html);
            $this->assertStringNotContainsString('Obecnie niedostępne', $html);

            return;
        }

        $this->assertStringContainsString($expected, $html);
        $this->assertSame(1, substr_count($html, 'class="product-card__stock '));
    }

    public function test_a_tile_used_alone_does_not_print_the_count(): void
    {
        $html = Blade::render(
            '<x-product-card :service="$service" :available-quantity="3" />',
            ['service' => $this->rental()]
        );

        $this->assertStringNotContainsString('Dostępne:', $html);
    }

    public function test_the_grid_renders_services_as_a_list_with_the_passed_style_and_theme(): void
    {
        $services = collect([$this->rental(), $this->rental()]);

        $html = Blade::render(
            '<x-product-grid :services="$services" :style="$style" theme="dark" :columns="4" heading-level="h2" />',
            ['services' => $services, 'style' => ProductCardStyle::Industrial]
        );

        $this->assertStringContainsString('product-grid--industrial', $html);
        $this->assertStringContainsString('product-grid--cols-4', $html);
        $this->assertStringContainsString('<ul class="product-grid__list" role="list">', $html);
        $this->assertSame(2, substr_count($html, '<li class="product-grid__cell"'));
        $this->assertSame(2, substr_count($html, 'product-card--industrial'));
        $this->assertSame(2, substr_count($html, 'product-card--dark'));
        $this->assertSame(2, substr_count($html, '<h2 class="product-card__title">'));
        $this->assertSame(2, preg_match_all('/<a[\s>]/', $html));
    }

    public function test_slotted_tiles_inherit_the_style_and_theme_of_the_grid(): void
    {
        $html = Blade::render(
            '<x-product-grid :style="$style" theme="dark" :columns="2"><x-product-card :service="$service" /></x-product-grid>',
            ['service' => $this->rental(), 'style' => ProductCardStyle::Catalog]
        );

        $this->assertStringContainsString('product-card--catalog', $html);
        $this->assertStringContainsString('product-card--dark', $html);
        $this->assertStringNotContainsString('<ul class="product-grid__list"', $html);
    }

    public function test_the_booking_wizard_tiles_are_radio_labels_without_links(): void
    {
        $services = Service::factory()->count(2)->create();

        $html = (string) $this->withViewErrors([])->view('booking-wizard.steps.service', ['services' => $services]);
        preg_match('/<form[^>]*id="service-selection-form".*?<\/form>/s', $html, $form);
        $this->assertNotEmpty($form);

        $this->assertSame(2, substr_count($form[0], 'type="radio"'));
        $this->assertSame(2, preg_match_all('/<article [^>]*class="product-card product-card--\w+ product-card--dark/', $form[0]));
        $this->assertSame(0, preg_match_all('/<a[\s>]/', $form[0]));
    }

    public function test_spec_rows_print_label_and_value(): void
    {
        $service = $this->rental([
            'metadata' => ['specs' => [
                ['label' => 'Moc maksymalna', 'value' => '2,2', 'unit' => 'kVA'],
                ['label' => 'Napięcie', 'value' => '230 V'],
            ]],
            'features' => ['Zawiera kabel'],
            'excerpt' => 'Krótki opis agregatu.',
        ]);
        $service->update(['metadata' => ['specs' => [
            ['label' => 'Moc maksymalna', 'value' => '2,2', 'unit' => 'kVA', 'highlight' => true],
            ['label' => 'Napięcie', 'value' => '230 V'],
        ]]]);

        $html = $this->renderCard($service, ProductCardStyle::Soft, 'light');

        $this->assertStringContainsString('<span class="product-card__spec-label">Moc maksymalna</span>', $html);
        $this->assertStringContainsString("<span class=\"product-card__spec-value\">2,2\u{00A0}kVA</span>", $html);
        // A feature without "label: value" is a value on its own; rows replace the excerpt.
        $this->assertStringContainsString('<span class="product-card__spec-value">Zawiera kabel</span>', $html);
        $this->assertStringNotContainsString('product-card__excerpt', $html);
    }

    public function test_the_excerpt_stands_in_when_there_are_no_rows(): void
    {
        $service = $this->rental(['metadata' => null, 'features' => [], 'excerpt' => 'Agregat w obudowie wyciszonej.']);

        $html = $this->renderCard($service, ProductCardStyle::Soft, 'light');

        $this->assertStringContainsString('<p class="product-card__excerpt">Agregat w obudowie wyciszonej.</p>', $html);
        $this->assertStringNotContainsString('product-card__spec-list', $html);
    }

    public function test_the_deposit_row_does_not_hide_the_short_description(): void
    {
        $service = $this->rental([
            'metadata' => null,
            'features' => [],
            'excerpt' => 'Agregat w obudowie wyciszonej.',
            'deposit_amount' => 500,
        ]);

        $html = $this->renderCard($service, ProductCardStyle::Technical, 'light');

        $excerpt = strpos($html, '<p class="product-card__excerpt">Agregat w obudowie wyciszonej.</p>');
        $deposit = strpos($html, "<span class=\"product-card__spec-value\">500\u{00A0}zł</span>");

        $this->assertNotFalse($excerpt);
        $this->assertNotFalse($deposit);
        $this->assertLessThan($deposit, $excerpt);
        $this->assertStringContainsString('<span class="product-card__spec-label">Kaucja</span>', $html);
        // One wrapper: it is one of the four subgrid rows of the tile.
        $this->assertSame(1, substr_count($html, 'class="product-card__specs"'));
    }

    public function test_the_daily_price_and_the_long_rate(): void
    {
        $service = $this->rental(['price_per_day' => 130, 'price_per_day_long' => 56, 'price_threshold_days' => 14]);

        $text = $this->visibleText($this->renderCard($service, ProductCardStyle::Soft, 'light'));

        $this->assertStringContainsString("130\u{00A0}zł brutto / doba", $text);
        $this->assertStringContainsString("od 14 dni: 56\u{00A0}zł / doba", $text);
        $this->assertStringNotContainsString('Cena na zapytanie', $text);
    }

    public function test_a_price_on_request_prints_no_amount(): void
    {
        $service = $this->rental(['price_on_request' => true, 'price_per_day' => 130, 'price_per_day_long' => 56, 'price_threshold_days' => 14]);

        $html = $this->renderCard($service, ProductCardStyle::Soft, 'light');

        $this->assertStringContainsString('<p class="product-card__on-request">Cena na zapytanie</p>', $html);
        $this->assertStringNotContainsString('product-card__amount', $html);
        $this->assertStringNotContainsString('product-card__long-rate', $html);
    }

    public function test_a_starting_price_has_the_od_prefix(): void
    {
        $service = Service::factory()->create(['price_from' => 200, 'price' => 250]);

        $html = $this->renderCard($service, ProductCardStyle::Soft, 'light');

        $this->assertStringContainsString('<span class="product-card__prefix">od</span>', $html);
        $this->assertStringContainsString("<span class=\"product-card__amount\">200\u{00A0}zł</span>", $html);
    }

    public function test_only_the_technical_style_prints_the_deposit_row(): void
    {
        $service = $this->rental(['deposit_amount' => 1000, 'metadata' => null, 'features' => []]);

        $technical = $this->renderCard($service, ProductCardStyle::Technical, 'light');

        $this->assertStringContainsString('<span class="product-card__spec-label">Kaucja</span>', $technical);
        $this->assertStringContainsString("<span class=\"product-card__spec-value\">1\u{00A0}000\u{00A0}zł</span>", $technical);
        $this->assertStringNotContainsString('Kaucja', $this->renderCard($service, ProductCardStyle::Soft, 'light'));
    }

    public function test_the_name_is_split_into_kind_and_model_at_the_brand(): void
    {
        $split = $this->renderCard($this->rental(['name' => 'Agregat prądotwórczy Honda EU 22i', 'brand' => 'Honda']), ProductCardStyle::Soft, 'light');

        $this->assertStringContainsString('<span class="product-card__kind">Agregat prądotwórczy</span>', $split);
        $this->assertStringContainsString('<span class="product-card__model">Honda EU 22i</span>', $split);

        $whole = $this->renderCard($this->rental(['name' => 'Agregat prądotwórczy', 'brand' => 'Honda']), ProductCardStyle::Soft, 'light');

        $this->assertStringNotContainsString('product-card__kind', $whole);
        $this->assertStringContainsString('<span class="product-card__model">Agregat prądotwórczy</span>', $whole);
    }

    #[DataProvider('stylesAndThemes')]
    public function test_spec_feature_and_excerpt_text_is_escaped(ProductCardStyle $style, string $theme): void
    {
        $withRows = $this->rental([
            'metadata' => ['specs' => [['label' => '<script>label</script>', 'value' => '<script>value</script>', 'highlight' => true]]],
            'features' => ['<script>feature</script>'],
        ]);
        $withExcerpt = $this->rental(['metadata' => null, 'features' => [], 'excerpt' => '<script>excerpt</script>', 'deposit_amount' => 500]);

        $html = $this->renderCard($withRows, $style, $theme).$this->renderCard($withExcerpt, $style, $theme);

        $this->assertStringNotContainsString('<script', $html);

        foreach (['label', 'value', 'feature', 'excerpt'] as $field) {
            $this->assertStringContainsString("&lt;script&gt;{$field}&lt;/script&gt;", $html);
        }
    }

    /**
     * The chip lies on the photo on its own white background, so it takes the badge tokens in both themes.
     */
    public function test_the_stock_chip_keeps_a_readable_surface_in_both_themes(): void
    {
        $css = (string) file_get_contents(resource_path('css/product-card.css'));

        $this->assertMatchesRegularExpression('/\n\.product-card__stock \{[^}]*background: #fff;/', $css);
        $this->assertMatchesRegularExpression('/\.product-card__stock--out \{ color: var\(--color-badge-error,/', $css);
        $this->assertMatchesRegularExpression('/\.product-card__stock--in \{ color: var\(--color-badge-success,/', $css);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function rental(array $attributes = []): Service
    {
        // The factory draws these at random and a tile prints them.
        return Service::factory()->itemRental()->create($attributes + [
            'description' => null,
            'price' => 100,
            'price_per_day' => 100,
            'price_per_hour' => null,
            'price_per_week' => null,
            'deposit_amount' => 500,
            'quantity_total' => 5,
        ]);
    }

    private function renderCard(Service $service, ProductCardStyle $style, string $theme): string
    {
        return Blade::render(
            '<x-product-card :service="$service" :style="$style" :theme="$theme" />',
            compact('service', 'style', 'theme')
        );
    }

    private function visibleText(string $html): string
    {
        return trim((string) preg_replace('/[ \t\r\n]+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)));
    }

    private function assertNoOtherTarget(string $html): void
    {
        $this->assertStringNotContainsString('tel:', $html);
        $this->assertStringNotContainsString('cart', $html);
        $this->assertStringNotContainsString('<button', $html);
        $this->assertStringNotContainsString('<form', $html);
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertStringNotContainsString('x-data', $html);
    }
}
