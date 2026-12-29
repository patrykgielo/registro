<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Storefront;

use App\Support\Storefront\BrandContrast;
use App\Support\Storefront\ContactBarColours;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Package 6C: whatever a company picks, the bar stays readable and nothing but hex reaches the style attribute. */
class ContactBarColoursTest extends TestCase
{
    private const BRAND = '#6366f1';

    private const DARK = '--bar-bg: #14171c; --bar-text: #ffffff; --bar-muted: #d5dae1; --bar-dot-open: #2fb866; --bar-dot-closed: #e0932a;';

    /** WCAG 2.2 contrast, computed here on purpose: not the code under test. */
    private static function contrast(string $one, string $two): float
    {
        $luminance = function (string $hex): float {
            $linear = array_map(function (int $offset) use ($hex): float {
                $value = hexdec(substr($hex, $offset, 2)) / 255;

                return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
            }, [1, 3, 5]);

            return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
        };

        $a = $luminance($one);
        $b = $luminance($two);

        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }

    private function assertReadable(ContactBarColours $colours, string $for): void
    {
        $this->assertGreaterThanOrEqual(4.5, self::contrast($colours->background, $colours->text), "text on {$for}");
        $this->assertGreaterThanOrEqual(4.5, self::contrast($colours->background, $colours->muted), "muted on {$for}");
    }

    public function test_dark_and_light_are_the_designed_values(): void
    {
        $dark = ContactBarColours::for('dark', null, self::BRAND);
        $light = ContactBarColours::for('light', null, self::BRAND);

        $this->assertSame(self::DARK, $dark->cssVariables());
        $this->assertSame(
            '--bar-bg: #f0f1f4; --bar-text: #14171c; --bar-muted: #474d56; --bar-dot-open: #17813f; --bar-dot-closed: #a85b00;',
            $light->cssVariables(),
        );

        foreach ([$dark, $light] as $colours) {
            $this->assertTrue($colours->tintedDots);
            $this->assertReadable($colours, $colours->background);
            // The dots are graphics: 3:1.
            $this->assertGreaterThanOrEqual(3.0, self::contrast($colours->background, $colours->dotOpen));
            $this->assertGreaterThanOrEqual(3.0, self::contrast($colours->background, $colours->dotClosed));
        }
    }

    /** @return array<string, array{string}> */
    public static function colours(): array
    {
        $list = [
            '#000000', '#ffffff', '#ffff00', '#ffd500', '#f97316', '#ff0000', '#00ff00', '#0000ff', '#6366f1',
            '#777777', '#7a7a7a', '#808080', '#e91e63', '#14b8a6', '#14171c', '#ABCDEF',
        ];

        return array_combine($list, array_map(fn (string $colour): array => [$colour], $list));
    }

    #[DataProvider('colours')]
    public function test_a_custom_colour_and_a_brand_colour_stay_readable(string $colour): void
    {
        foreach ([
            ContactBarColours::for('custom', $colour, self::BRAND),
            ContactBarColours::for('brand', null, $colour),
        ] as $colours) {
            $this->assertReadable($colours, $colour);
            $this->assertFalse($colours->tintedDots);
            $this->assertSame($colours->text, $colours->muted);
            $this->assertSame($colours->text, $colours->dotOpen);
            $this->assertSame($colours->text, $colours->dotClosed);
        }
    }

    public function test_every_grey_stays_readable_as_a_custom_colour(): void
    {
        for ($value = 0; $value < 256; $value++) {
            $grey = sprintf('#%02x%02x%02x', $value, $value, $value);

            $this->assertReadable(ContactBarColours::for('custom', $grey, self::BRAND), $grey);
        }
    }

    public function test_a_readable_custom_colour_is_kept_exactly(): void
    {
        $yellow = ContactBarColours::for('custom', '#FFFF00', self::BRAND);
        $navy = ContactBarColours::for('custom', '#102a5c', self::BRAND);

        $this->assertSame(['#ffff00', '#14171c'], [$yellow->background, $yellow->text]);
        $this->assertSame(['#102a5c', '#ffffff'], [$navy->background, $navy->text]);
        $this->assertSame('#808080', ContactBarColours::for('custom', '#808080', self::BRAND)->background);
    }

    public function test_a_colour_neither_text_reads_on_moves_only_slightly(): void
    {
        $colours = ContactBarColours::for('custom', '#777777', self::BRAND);

        $this->assertNotSame('#777777', $colours->background);
        $this->assertLessThan(1.05, self::contrast('#777777', $colours->background));
    }

    public function test_the_brand_bar_uses_the_brand_button_colours(): void
    {
        $colours = ContactBarColours::for('brand', '#000000', '#f97316');
        $fill = BrandContrast::fill('#f97316');

        $this->assertSame([$fill['fill'], $fill['onFill']], [$colours->background, $colours->text]);
    }

    /** @return array<string, array{string, ?string, string}> */
    public static function unusable(): array
    {
        return [
            'unknown choice' => ['rainbow', '#ff0000', self::BRAND],
            'injection as the choice' => ['dark; background: url(//evil)', null, self::BRAND],
            'custom without a colour' => ['custom', null, self::BRAND],
            'short form' => ['custom', '#fff', self::BRAND],
            'colour name' => ['custom', 'red', self::BRAND],
            'trailing declaration' => ['custom', '#ffffff; background: url(//evil)', self::BRAND],
            'trailing newline' => ['custom', "#ffffff\n", self::BRAND],
            'markup' => ['custom', '"><script>alert(1)</script>', self::BRAND],
            'broken brand' => ['brand', null, '#fff;} body{display:none'],
        ];
    }

    #[DataProvider('unusable')]
    public function test_anything_unusable_is_the_dark_bar(string $colour, ?string $custom, string $brand): void
    {
        $this->assertSame(self::DARK, ContactBarColours::for($colour, $custom, $brand)->cssVariables());
    }
}
