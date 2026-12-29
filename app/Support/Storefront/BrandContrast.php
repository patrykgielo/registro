<?php

declare(strict_types=1);

namespace App\Support\Storefront;

use App\Support\ColorScaleGenerator;

/**
 * Brand-coloured CSS variables of the product tiles with WCAG 2.2 contrast guaranteed for any brand colour.
 * Darkening scales the channels towards black and lightening blends towards white, so the hue stays.
 *
 *  --brand-fill       button background: the brand, darkened only until white text is >= 4.5:1.
 *                     A LIGHT brand (white text below 3:1, e.g. yellow, orange) stays as it is instead.
 *  --brand-on-fill    text on the fill: white, or near-black on a light brand
 *  --brand-ink        brand-coloured text on white, on the grey panel and on the tint
 *  --brand-ink-dark   the same on the dark surface and on the dark tint
 *  --brand-tint(-dark) faint brand background
 */
final class BrandContrast
{
    private const MIN_TEXT_RATIO = 4.5;

    /** Below this white-on-brand ratio, darkening would turn the brand into another colour. */
    private const LIGHT_BRAND_RATIO = 3.0;

    /** Aimed above the minimum: brand-coloured text is small. A brand already past it is kept. */
    private const INK_RATIO = 6.0;

    private const INK_DARK_RATIO = 7.0;

    private const WHITE = '#ffffff';

    private const DARK_TEXT = '#14171c';

    private const LIGHT_PANEL = '#f0f2f4';

    private const DARK_SURFACE = '#1b1f25';

    private const TINT_STRENGTH = 0.11;

    private const TINT_DARK_STRENGTH = 0.16;

    private const STEP = 0.005;

    /**
     * @return string declarations for a `:root` block
     *
     * @throws \InvalidArgumentException on anything but #RGB / #RRGGBB (the value lands in a <style> tag)
     */
    public static function cssVariables(string $hex): string
    {
        $brand = ColorScaleGenerator::generate($hex)['500']; // validated, lower-case #rrggbb

        ['fill' => $fill, 'onFill' => $onFill] = self::fill($brand);

        $tint = self::mix(self::WHITE, $brand, self::TINT_STRENGTH);
        $tintDark = self::mix(self::DARK_SURFACE, $brand, self::TINT_DARK_STRENGTH);

        $variables = [
            '--brand-fill' => $fill,
            '--brand-on-fill' => $onFill,
            '--brand-ink' => self::shift($brand, '#000000', [self::WHITE, self::LIGHT_PANEL, $tint], self::INK_RATIO),
            '--brand-ink-dark' => self::shift($brand, self::WHITE, [self::DARK_SURFACE, $tintDark], self::INK_DARK_RATIO),
            '--brand-tint' => $tint,
            '--brand-tint-dark' => $tintDark,
        ];

        return implode("\n    ", array_map(
            fn (string $name, string $value): string => "{$name}: {$value};",
            array_keys($variables),
            $variables,
        ));
    }

    /**
     * The brand as a background with readable text: `--brand-fill` and `--brand-on-fill`.
     *
     * @return array{fill: string, onFill: string}
     *
     * @throws \InvalidArgumentException on anything but #RGB / #RRGGBB
     */
    public static function fill(string $hex): array
    {
        $brand = ColorScaleGenerator::generate($hex)['500'];

        if (self::ratio($brand, self::WHITE) < self::LIGHT_BRAND_RATIO) {
            return ['fill' => $brand, 'onFill' => self::DARK_TEXT];
        }

        return ['fill' => self::shift($brand, '#000000', [self::WHITE], self::MIN_TEXT_RATIO), 'onFill' => self::WHITE];
    }

    /**
     * A colour chosen as a background, kept exact: white or near-black text, whichever reads better. Only when
     * neither reaches 4.5:1 (some mid tones) does the background move, to the nearer side.
     *
     * @return array{background: string, text: string}
     *
     * @throws \InvalidArgumentException on anything but #RGB / #RRGGBB
     */
    public static function surface(string $hex): array
    {
        $colour = ColorScaleGenerator::generate($hex)['500'];
        $white = self::ratio($colour, self::WHITE);
        $dark = self::ratio($colour, self::DARK_TEXT);

        if (max($white, $dark) >= self::MIN_TEXT_RATIO) {
            return ['background' => $colour, 'text' => $white >= $dark ? self::WHITE : self::DARK_TEXT];
        }

        $darker = self::shift($colour, '#000000', [self::WHITE], self::MIN_TEXT_RATIO);
        $lighter = self::shift($colour, self::WHITE, [self::DARK_TEXT], self::MIN_TEXT_RATIO);

        return self::ratio($colour, $darker) <= self::ratio($colour, $lighter)
            ? ['background' => $darker, 'text' => self::WHITE]
            : ['background' => $lighter, 'text' => self::DARK_TEXT];
    }

    /**
     * $colour moved towards $target just far enough to reach $minimum against every background.
     *
     * @param  list<string>  $backgrounds
     */
    private static function shift(string $colour, string $target, array $backgrounds, float $minimum): string
    {
        for ($amount = 0.0; $amount < 1.0; $amount += self::STEP) {
            $candidate = self::mix($colour, $target, $amount);

            foreach ($backgrounds as $background) {
                if (self::ratio($candidate, $background) < $minimum) {
                    continue 2;
                }
            }

            return $candidate;
        }

        return $target;
    }

    /** @param  float  $amount  0 = all $from, 1 = all $to */
    private static function mix(string $from, string $to, float $amount): string
    {
        $from = self::channels($from);
        $to = self::channels($to);

        return sprintf('#%02x%02x%02x', ...array_map(
            fn (int $a, int $b): int => (int) round($a + ($b - $a) * $amount),
            $from,
            $to,
        ));
    }

    /** @return array{int, int, int} */
    private static function channels(string $hex): array
    {
        return [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
    }

    private static function ratio(string $one, string $two): float
    {
        $a = self::luminance($one);
        $b = self::luminance($two);

        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }

    /** WCAG relative luminance. */
    private static function luminance(string $hex): float
    {
        [$r, $g, $b] = array_map(function (int $channel): float {
            $value = $channel / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, self::channels($hex));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }
}
