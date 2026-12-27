<?php

declare(strict_types=1);

namespace Tests\Feature\Storefront;

use App\Support\Settings\SettingsManager;
use App\Support\Storefront\BrandContrast;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\HtmlString;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The tile colours derived from the brand: every text/background pair the design uses reaches 4.5:1.
 * The contrast maths is repeated here on purpose (WCAG formula), not borrowed from the class under test.
 */
class BrandContrastTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, string> */
    private function variables(string $hex): array
    {
        preg_match_all('/(--brand-[a-z-]+): (#[0-9a-f]{6});/', BrandContrast::cssVariables($hex), $matches);

        return array_combine($matches[1], $matches[2]);
    }

    /** @return array{float, float, float} */
    private function rgb(string $hex): array
    {
        return array_map(fn (string $pair): float => hexdec($pair) / 255, str_split(substr($hex, 1), 2));
    }

    private function luminance(string $hex): float
    {
        [$r, $g, $b] = array_map(
            fn (float $c): float => $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4,
            $this->rgb($hex),
        );

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    private function ratio(string $one, string $two): float
    {
        $a = $this->luminance($one);
        $b = $this->luminance($two);

        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }

    private function hue(string $hex): ?float
    {
        [$r, $g, $b] = $this->rgb($hex);
        $max = max($r, $g, $b);
        $delta = $max - min($r, $g, $b);

        if ($delta < 0.02) {
            return null;
        }

        $hue = match ($max) {
            $r => fmod(($g - $b) / $delta, 6),
            $g => ($b - $r) / $delta + 2,
            default => ($r - $g) / $delta + 4,
        } * 60;

        return $hue < 0 ? $hue + 360 : $hue;
    }

    /** @return array<string, array{string}> */
    public static function brands(): array
    {
        return array_map(fn (string $hex): array => [$hex], array_combine(
            $all = ['#6366f1', '#000000', '#ffffff', '#ff0000', '#00ff00', '#0000ff', '#ffff00', '#00ffff', '#ff00ff',
                '#facc15', '#f97316', '#ef4444', '#3b82f6', '#22c55e', '#0f766e', '#1e3a8a', '#777777', '#1b1f25', '#fffbe6', '#abc'],
            $all,
        ));
    }

    #[DataProvider('brands')]
    public function test_every_pair_reaches_contrast_and_keeps_the_hue(string $brand): void
    {
        $v = $this->variables($brand);

        $this->assertSame(
            ['--brand-fill', '--brand-on-fill', '--brand-ink', '--brand-ink-dark', '--brand-tint', '--brand-tint-dark'],
            array_keys($v),
        );

        $this->assertContains($v['--brand-on-fill'], ['#ffffff', '#14171c']);
        $this->assertGreaterThanOrEqual(4.5, $this->ratio($v['--brand-on-fill'], $v['--brand-fill']), 'text on fill');

        foreach (['#ffffff', '#f0f2f4', $v['--brand-tint']] as $background) {
            $this->assertGreaterThanOrEqual(4.5, $this->ratio($v['--brand-ink'], $background), "ink on {$background}");
        }

        foreach (['#1b1f25', $v['--brand-tint-dark']] as $background) {
            $this->assertGreaterThanOrEqual(4.5, $this->ratio($v['--brand-ink-dark'], $background), "dark ink on {$background}");
        }

        $hex = strlen($brand) === 4 ? '#'.$brand[1].$brand[1].$brand[2].$brand[2].$brand[3].$brand[3] : $brand;

        if ($this->hue($hex) !== null) {
            foreach (['--brand-fill', '--brand-ink', '--brand-ink-dark'] as $name) {
                if ($this->hue($v[$name]) !== null) {
                    $difference = abs($this->hue($v[$name]) - $this->hue($hex));
                    $this->assertLessThan(4, min($difference, 360 - $difference), "{$name} changed hue");
                }
            }
        }
    }

    public function test_the_fill_is_darkened_only_as_far_as_white_text_needs(): void
    {
        $this->assertSame('#0f766e', $this->variables('#0f766e')['--brand-fill'], 'a brand that passes is kept');

        foreach (['#6366f1', '#3b82f6', '#ef4444'] as $brand) {
            $fill = $this->variables($brand)['--brand-fill'];
            $this->assertNotSame($brand, $fill);
            $this->assertSame('#ffffff', $this->variables($brand)['--brand-on-fill']);
            $this->assertLessThan(4.6, $this->ratio('#ffffff', $fill), "{$brand} darkened further than needed");
        }
    }

    public function test_a_light_brand_keeps_its_colour_with_dark_text(): void
    {
        foreach (['#facc15', '#f97316', '#22c55e', '#ffffff'] as $brand) {
            $v = $this->variables($brand);
            $this->assertSame([$brand, '#14171c'], [$v['--brand-fill'], $v['--brand-on-fill']]);
        }
    }

    public function test_the_default_brand_stays_near_the_approved_design(): void
    {
        $approved = [
            '--brand-ink' => '#4346c4',
            '--brand-ink-dark' => '#b4b6ff',
            '--brand-tint' => '#eeeffd',
            '--brand-tint-dark' => '#262a4a',
        ];
        $v = $this->variables('#6366f1');

        foreach ($approved as $name => $hex) {
            foreach ($this->rgb($hex) as $i => $channel) {
                $this->assertEqualsWithDelta($channel * 255, $this->rgb($v[$name])[$i] * 255, 18, $name);
            }
        }
    }

    public function test_only_hex_colours_are_accepted(): void
    {
        foreach (['red', '#12345', '#fff;}</style><script>', 'rgb(0,0,0)', ''] as $bad) {
            try {
                BrandContrast::cssVariables($bad);
                $this->fail("accepted: {$bad}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_storefront_layout_emits_the_variables_of_the_tenant_brand(): void
    {
        app(SettingsManager::class)->set('design.brand_color', '#0f766e');

        $html = view('layouts.app', ['slot' => new HtmlString(''), 'errors' => new ViewErrorBag])->render();

        $this->assertStringContainsString('--brand-fill: #0f766e;', $html);
        $this->assertStringContainsString('--brand-on-fill: #ffffff;', $html);
        $this->assertStringContainsString('--brand-tint-dark: ', $html);
    }
}
