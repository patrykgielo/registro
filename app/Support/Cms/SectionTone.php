<?php

declare(strict_types=1);

namespace App\Support\Cms;

use App\Support\Storefront\ProductGridStyle;

/**
 * How a section with a background looks to its content: text colour on the section, colour theme of the product
 * tiles in it and whether the frameless tile style needs a surface of its own. Reads the BlockStyling keys.
 *
 * The class names must also appear in a Blade file: the production asset build does not scan `app/`.
 */
final readonly class SectionTone
{
    /** Highest luminance white text reaches 4.5:1 on. */
    private const WHITE_TEXT_MAX_LUMINANCE = 0.183;

    /** An overlay this dark carries white text over a photo; a mid tone would not. */
    private const DARK_OVERLAY_MAX_LUMINANCE = 0.06;

    /** Lowest luminance the subheading grey (text-gray-600) reaches 4.5:1 on. */
    private const DARK_TEXT_MIN_LUMINANCE = 0.575;

    /**
     * @param  'light'|'dark'  $cardTheme
     * @param  array<string, mixed>  $data  the block's data with the old `background_color` keys translated;
     *                                      this is what `section-wrapper` has to get
     */
    public function __construct(
        public bool $isDark,
        public string $cardTheme,
        public bool $cardSurface,
        public string $headingClass,
        public string $subheadingClass,
        public array $data,
        /** For the category blocks: their own text on the section has to be light. */
        public bool $lightText,
        /** Neither light nor dark text reaches 4.5:1 all over: the text gets a white surface of its own. */
        public bool $textSurface,
    ) {}

    /** Heading of a category block; {@see $headingClass} is what the older blocks print. */
    public function contrastHeadingClass(): string
    {
        return $this->lightText ? 'text-white' : 'text-gray-900';
    }

    public function contrastSubheadingClass(): string
    {
        return $this->lightText ? 'text-white' : 'text-gray-600';
    }

    /** @param  array<string, mixed>  $data  block data, untrusted */
    public static function forBlock(array $data): self
    {
        $data = self::translateOldBackground($data);
        $type = $data['background_type'] ?? 'none';
        $colour = $data['background_color'] ?? null;

        $isDark = $type === 'solid' && is_string($colour) && self::isColorDark($colour);
        $cardTheme = ProductGridStyle::themeForBlock($data, $isDark);

        // The frameless catalogue style writes straight on the section. Its faintest text (#626871 light,
        // #9da4ae dark; brand ink is stronger) reaches 4.5:1 only on a background of relative luminance
        // >= 0.8 resp. <= 0.042. Otherwise, and on a gradient or a photo, it gets its own surface.
        $luminance = match ($type) {
            'solid' => self::luminanceOf(is_string($colour) ? $colour : '#ffffff'),
            'gradient', 'image' => null,
            default => 1.0,
        };

        [$lightText, $textSurface] = self::textOn($type, $data);

        return new self(
            isDark: $isDark,
            cardTheme: $cardTheme,
            cardSurface: $luminance === null || ($cardTheme === 'dark' ? $luminance > 0.042 : $luminance < 0.8),
            headingClass: $isDark ? 'text-white' : 'text-gray-900',
            subheadingClass: $isDark ? 'text-white/80' : 'text-gray-600',
            data: $data,
            lightText: $lightText,
            textSurface: $textSurface,
        );
    }

    /**
     * What text written straight on the section needs, from what `section-wrapper` paints (same defaults).
     * A photo counts as dark under a dark overlay of at least 50%; any other photo is unknown.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: bool, 1: bool} light text, own surface
     */
    private static function textOn(mixed $type, array $data): array
    {
        $light = [true, false];
        $dark = [false, false];
        $surface = [false, true];

        if ($type === 'image') {
            if (! is_string($data['background_image'] ?? null) || $data['background_image'] === '') {
                return $dark;
            }

            $overlay = self::luminanceOf($data['overlay_color'] ?? '#000000');
            $opacity = $data['overlay_opacity'] ?? 50;

            return ($data['background_overlay'] ?? false) && $overlay !== null && $overlay <= self::DARK_OVERLAY_MAX_LUMINANCE
                && is_numeric($opacity) && (int) $opacity >= 50 ? $light : $surface;
        }

        $colours = match ($type) {
            'solid' => [$data['background_color'] ?? '#ffffff'],
            'gradient' => self::gradientSamples($data['gradient_from'] ?? '#0891b2', $data['gradient_to'] ?? '#0e7490'),
            default => null,
        };

        // No background of its own: the light page.
        if ($colours === null) {
            return $dark;
        }

        $luminances = array_map(self::luminanceOf(...), $colours);

        return match (true) {
            in_array(null, $luminances, true) => $surface,
            max($luminances) <= self::WHITE_TEXT_MAX_LUMINANCE => $light,
            min($luminances) >= self::DARK_TEXT_MIN_LUMINANCE => $dark,
            default => $surface,
        };
    }

    /**
     * Colours along a gradient, not only its stops: halfway between two hues can be darker than both.
     *
     * @return list<?string>
     */
    private static function gradientSamples(mixed $from, mixed $to): array
    {
        $from = self::channels($from);
        $to = self::channels($to);

        if ($from === null || $to === null) {
            return [null];
        }

        return array_map(
            fn (float $at): string => sprintf('#%02x%02x%02x', ...array_map(
                fn (int $a, int $b): int => (int) round($a + ($b - $a) * $at), $from, $to,
            )),
            [0.0, 0.25, 0.5, 0.75, 1.0],
        );
    }

    /**
     * Blocks saved before the background options stored a colour NAME in `background_color`.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function translateOldBackground(array $data): array
    {
        if (($data['background_type'] ?? null) || ! isset($data['background_color'])) {
            return $data;
        }

        $colour = match ($data['background_color']) {
            'white' => '#ffffff',
            'neutral-50' => '#f9fafb',
            'primary-50' => '#f0f9ff',
            'dark' => '#1f2937',
            default => null,
        };

        return $colour === null ? $data : ['background_type' => 'solid', 'background_color' => $colour] + $data;
    }

    private static function isColorDark(string $hex): bool
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }
        $r = hexdec(substr($hex, 0, 2));
        $g = hexdec(substr($hex, 2, 2));
        $b = hexdec(substr($hex, 4, 2));

        return (0.299 * $r + 0.587 * $g + 0.114 * $b) / 255 < 0.5;
    }

    /** WCAG relative luminance, null for anything but a hex colour. */
    private static function luminanceOf(mixed $colour): ?float
    {
        $channels = self::channels($colour);

        if ($channels === null) {
            return null;
        }

        [$r, $g, $b] = array_map(function (int $channel): float {
            $value = $channel / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, $channels);

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    /** @return ?array{int, int, int} */
    private static function channels(mixed $colour): ?array
    {
        if (! is_string($colour) || preg_match('/^#?([0-9a-f]{3}|[0-9a-f]{6})$/i', $colour, $match) !== 1) {
            return null;
        }
        $hex = strlen($match[1]) === 3 ? preg_replace('/./', '$0$0', $match[1]) : $match[1];

        return array_map('hexdec', str_split($hex, 2));
    }
}
