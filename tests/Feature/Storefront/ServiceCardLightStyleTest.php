<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Models\Service;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * "Styl kart: Jasny" in the CMS grid used to do nothing for a product with a photo: the card
 * forced the dark look whenever `featured_image` was set, and the block sent the same value
 * ('default') for "Jasny" as for "nobody chose". Now an explicit "Jasny" is `variant="light"`
 * and wins over the photo; every other caller renders as before.
 */
class ServiceCardLightStyleTest extends TestCase
{
    use RefreshDatabase;

    private const PHOTO = 'services/mlot.jpg';

    public function test_light_card_with_a_photo_shows_it_as_an_image_on_the_light_surface(): void
    {
        $service = $this->serviceWithPhoto(['name' => 'Młot udarowy', 'is_popular' => true]);

        $html = $this->renderCard($service, 'light');

        $this->assertLightPhotoCard($html);
        $this->assertStringContainsString('src="'.asset('storage/'.self::PHOTO).'"', $html);
        $this->assertStringContainsString('alt="Młot udarowy"', $html);
        $this->assertStringContainsString('loading="lazy"', $html);
        $this->assertStringContainsString('aspect-[4/3]', $html);
        $this->assertStringContainsString('object-cover', $html);
        // The photo takes the place of the generic icon tile.
        $this->assertStringNotContainsString('service-card__icon', $html);
        // The badge sits inside the photo, above the z-10 content block that follows it in the DOM.
        $this->assertStringContainsString('service-card__badge absolute top-8 right-8 z-20 ', $html);
        // Availability badge gets the light-surface tokens.
        $this->assertStringContainsString('text-badge-success', $html);
        $this->assertStringNotContainsString('badge-success-dark', $html);
    }

    /**
     * @return array<string, array{0: ?string}>
     */
    public static function variantsThatStayDark(): array
    {
        return [
            'no variant passed' => [null],
            'default (automatic on a light section)' => ['default'],
            'dark' => ['dark'],
        ];
    }

    #[DataProvider('variantsThatStayDark')]
    public function test_a_card_with_a_photo_stays_dark_unless_light_was_chosen(?string $variant): void
    {
        $service = $this->serviceWithPhoto(['is_popular' => true]);

        $html = $this->renderCard($service, $variant);

        $this->assertDarkPhotoCard($html);
        $this->assertStringContainsString('service-card__icon', $html);
        $this->assertStringContainsString('text-badge-success-dark', $html);
        $this->assertStringContainsString('service-card__badge absolute top-4 right-4 z-10 ', $html);
    }

    public function test_light_card_without_a_photo_keeps_the_icon_tile(): void
    {
        $service = Service::factory()->itemRental()->create(['featured_image' => null, 'is_popular' => true]);

        $html = $this->renderCard($service, 'light');

        $this->assertLightIconCard($html);
        $this->assertStringContainsString('service-card__badge absolute top-4 right-4 z-10 ', $html);
    }

    public function test_the_photo_alt_is_escaped(): void
    {
        $service = $this->serviceWithPhoto(['name' => 'Młot "Hilti" <5 kg>']);

        $html = $this->renderCard($service, 'light');

        $this->assertStringContainsString('alt="Młot &quot;Hilti&quot; &lt;5 kg&gt;"', $html);
        $this->assertStringNotContainsString('alt="Młot "Hilti"', $html);
    }

    /**
     * A card with a photo is dark unless light was chosen; one without a photo follows the variant
     * alone. Only the latter tells "dark" and "automatic" apart, so every row runs both ways.
     *
     * @return array<string, array{0: ?string, 1: ?string, 2: bool, 3: bool}> stored value (null = key
     *                                                                        absent), section background, light card expected with a photo, light card expected without one
     */
    public static function storedBlockValues(): array
    {
        return [
            'Jasny on a plain section' => ['default', null, true, true],
            'Jasny on a dark section' => ['default', '#1f2937', true, true],
            'Automatyczny on a plain section' => ['auto', null, false, true],
            'Automatyczny on a dark section' => ['auto', '#1f2937', false, false],
            'Ciemny on a plain section' => ['dark', null, false, false],
            'no key on a plain section' => [null, null, false, true],
            'no key on a dark section' => [null, '#1f2937', false, false],
            'unexpected value on a plain section' => ['neon', null, false, true],
            'unexpected value on a dark section' => ['neon', '#1f2937', false, false],
        ];
    }

    #[DataProvider('storedBlockValues')]
    public function test_the_content_grid_passes_the_stored_style_to_a_card_with_a_photo(
        ?string $stored,
        ?string $background,
        bool $lightWithPhoto,
        bool $lightWithoutPhoto,
    ): void {
        $html = $this->renderGrid($this->serviceWithPhoto(), $stored, $background);

        $lightWithPhoto ? $this->assertLightPhotoCard($html) : $this->assertDarkPhotoCard($html);
    }

    #[DataProvider('storedBlockValues')]
    public function test_the_content_grid_passes_the_stored_style_to_a_card_without_a_photo(
        ?string $stored,
        ?string $background,
        bool $lightWithPhoto,
        bool $lightWithoutPhoto,
    ): void {
        $service = Service::factory()->itemRental()->create(['featured_image' => null]);

        $html = $this->renderGrid($service, $stored, $background);

        $lightWithoutPhoto ? $this->assertLightIconCard($html) : $this->assertDarkIconCard($html);
    }

    private function renderGrid(Service $service, ?string $stored, ?string $background): string
    {
        $data = [
            'content_type' => 'services',
            'content_items' => [$service->id],
            'columns' => '3',
        ];

        if ($stored !== null) {
            $data['service_card_variant'] = $stored;
        }

        if ($background !== null) {
            $data['background_type'] = 'solid';
            $data['background_color'] = $background;
        }

        return Blade::render('<x-content-blocks.content-grid :data="$data" />', ['data' => $data]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function serviceWithPhoto(array $attributes = []): Service
    {
        return Service::factory()->itemRental()->create(['featured_image' => self::PHOTO, ...$attributes]);
    }

    private function renderCard(Service $service, ?string $variant): string
    {
        $variantAttribute = $variant === null ? '' : ' variant="'.$variant.'"';

        return Blade::render(
            '<x-ios.service-card :service="$service"'.$variantAttribute.' :available-quantity="3" />',
            ['service' => $service]
        );
    }

    private function assertLightPhotoCard(string $html): void
    {
        $this->assertStringContainsString('<img', $html);
        $this->assertStringContainsString('bg-white shadow-md', $html);
        $this->assertStringNotContainsString('service-card-dark', $html);
        $this->assertStringNotContainsString('background-image', $html);
        $this->assertStringNotContainsString('service-card-bg-image', $html);
        $this->assertStringNotContainsString('service-card-bg-overlay', $html);
    }

    private function assertDarkPhotoCard(string $html): void
    {
        $this->assertStringContainsString('service-card-dark', $html);
        $this->assertStringContainsString("background-image: url('".asset('storage/'.self::PHOTO)."')", $html);
        $this->assertStringContainsString('service-card-bg-overlay', $html);
        $this->assertStringNotContainsString('<img', $html);
    }

    private function assertLightIconCard(string $html): void
    {
        $this->assertStringContainsString('bg-white shadow-md', $html);
        $this->assertStringContainsString('service-card__icon', $html);
        $this->assertStringNotContainsString('service-card-dark', $html);
        $this->assertStringNotContainsString('<img', $html);
    }

    private function assertDarkIconCard(string $html): void
    {
        $this->assertStringContainsString('service-card-dark', $html);
        $this->assertStringContainsString('service-card__icon', $html);
        $this->assertStringNotContainsString('bg-white shadow-md', $html);
        $this->assertStringNotContainsString('<img', $html);
    }
}
