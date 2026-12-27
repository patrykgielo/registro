<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Support\Cms\SectionTone;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Which text colour the category blocks write straight on a section background. */
class SectionToneTest extends TestCase
{
    private const DARK_GRADIENT = ['background_type' => 'gradient', 'gradient_from' => '#111827', 'gradient_to' => '#1e3a8a'];

    private const PHOTO = ['background_type' => 'image', 'background_image' => 'bg/a.jpg'];

    /** @return array<string, array{0: array<string, mixed>, 1: string}> */
    public static function backgrounds(): array
    {
        return [
            'none' => [[], 'dark'],
            'white' => [['background_type' => 'solid', 'background_color' => '#ffffff'], 'dark'],
            'pale yellow' => [['background_type' => 'solid', 'background_color' => '#fde68a'], 'dark'],
            'near black' => [['background_type' => 'solid', 'background_color' => '#111827'], 'light'],
            'old dark key' => [['background_color' => 'dark'], 'light'],
            'mid grey' => [['background_type' => 'solid', 'background_color' => '#888888'], 'surface'],
            'not a colour' => [['background_type' => 'solid', 'background_color' => 'red'], 'surface'],
            'dark gradient' => [self::DARK_GRADIENT, 'light'],
            'light gradient' => [['background_type' => 'gradient', 'gradient_from' => '#ffffff', 'gradient_to' => '#fef3c7'], 'dark'],
            // White is 3.7:1 on the first stop, grey 2.5:1 on the second
            'panel default gradient' => [['background_type' => 'gradient'], 'surface'],
            'dark to light gradient' => [['background_type' => 'gradient', 'gradient_from' => '#111827', 'gradient_to' => '#ffffff'], 'surface'],
            // Both stops carry grey text (0.62, 0.66), halfway between them does not (0.55)
            'light stops, darker between' => [['background_type' => 'gradient', 'gradient_from' => '#00f000', 'gradient_to' => '#ffbfff'], 'surface'],
            'broken gradient' => [['background_type' => 'gradient', 'gradient_from' => ['x']], 'surface'],
            'photo' => [self::PHOTO, 'surface'],
            'photo, dark overlay' => [self::PHOTO + ['background_overlay' => true], 'light'],
            'photo, dark overlay 70' => [self::PHOTO + ['background_overlay' => true, 'overlay_opacity' => '70'], 'light'],
            'photo, thin overlay' => [self::PHOTO + ['background_overlay' => true, 'overlay_opacity' => '40'], 'surface'],
            'photo, mid tone overlay' => [self::PHOTO + ['background_overlay' => true, 'overlay_color' => '#767676'], 'surface'],
            'photo, light overlay' => [self::PHOTO + ['background_overlay' => true, 'overlay_color' => '#ffffff', 'overlay_opacity' => '80'], 'surface'],
            'photo, overlay switched off' => [self::PHOTO + ['background_overlay' => false, 'overlay_opacity' => '80'], 'surface'],
            'image type without a photo' => [['background_type' => 'image'], 'dark'],
        ];
    }

    /** @param  array<string, mixed>  $data */
    #[DataProvider('backgrounds')]
    public function test_the_text_reads_on_the_background(array $data, string $expected): void
    {
        $tone = SectionTone::forBlock($data);

        $this->assertSame($expected, match (true) {
            $tone->textSurface => 'surface',
            $tone->lightText => 'light',
            default => 'dark',
        });
        $this->assertSame($expected === 'light' ? 'text-white' : 'text-gray-900', $tone->contrastHeadingClass());
        $this->assertSame($expected === 'light' ? 'text-white' : 'text-gray-600', $tone->contrastSubheadingClass());
    }

    /** The asset build scans views, not app/: a class named only in SectionTone would not exist in the CSS. */
    public function test_every_class_it_returns_is_written_in_a_view(): void
    {
        $view = (string) file_get_contents(resource_path('views/components/blocks/partials/section-heading.blade.php'));

        foreach (self::backgrounds() as [$data]) {
            $tone = SectionTone::forBlock($data);

            foreach ([$tone->headingClass, $tone->subheadingClass, $tone->contrastHeadingClass(), $tone->contrastSubheadingClass()] as $class) {
                $this->assertMatchesRegularExpression('#(?<![\w/-])'.preg_quote($class, '#').'(?![\w/-])#', $view);
            }
        }
    }
}
