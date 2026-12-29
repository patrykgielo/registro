<?php

declare(strict_types=1);

namespace App\Support\Storefront;

use App\Support\Settings\SettingsManager;
use InvalidArgumentException;

/**
 * Colours of the contact bar. Every choice keeps the text at 4.5:1 or better. The values are printed into a style
 * attribute, so only constants and BrandContrast's own hex output ever leave this class.
 */
final readonly class ContactBarColours
{
    public const DARK = 'dark';

    public const LIGHT = 'light';

    public const BRAND = 'brand';

    public const CUSTOM = 'custom';

    public const CHOICES = [self::DARK, self::LIGHT, self::BRAND, self::CUSTOM];

    private function __construct(
        public string $background,
        public string $text,
        public string $muted,
        public string $dotOpen,
        public string $dotClosed,
        /** False on a brand or custom colour: the dots use the text colour and differ by fill, not by hue. */
        public bool $tintedDots,
    ) {}

    public static function current(): self
    {
        $settings = app(SettingsManager::class);

        return self::for($settings->contactBarColour(), $settings->contactBarCustomColour(), $settings->brandColor());
    }

    /** Anything unknown or unreadable is the dark bar. */
    public static function for(string $colour, ?string $custom, string $brand): self
    {
        if ($colour === self::LIGHT) {
            return new self('#f0f1f4', '#14171c', '#474d56', '#17813f', '#a85b00', true);
        }

        if ($colour === self::BRAND) {
            try {
                ['fill' => $background, 'onFill' => $text] = BrandContrast::fill($brand);

                return self::solid($background, $text);
            } catch (InvalidArgumentException) {
                return self::dark();
            }
        }

        if ($colour === self::CUSTOM && self::isColour($custom)) {
            ['background' => $background, 'text' => $text] = BrandContrast::surface($custom);

            return self::solid($background, $text);
        }

        return self::dark();
    }

    /** #RRGGBB and nothing else. */
    public static function isColour(mixed $value): bool
    {
        return is_string($value) && preg_match('/^#[0-9a-fA-F]{6}\z/', $value) === 1;
    }

    public function cssVariables(): string
    {
        return "--bar-bg: {$this->background}; --bar-text: {$this->text}; --bar-muted: {$this->muted}; "
            ."--bar-dot-open: {$this->dotOpen}; --bar-dot-closed: {$this->dotClosed};";
    }

    private static function dark(): self
    {
        return new self('#14171c', '#ffffff', '#d5dae1', '#2fb866', '#e0932a', true);
    }

    private static function solid(string $background, string $text): self
    {
        return new self($background, $text, $text, $text, $text, false);
    }
}
