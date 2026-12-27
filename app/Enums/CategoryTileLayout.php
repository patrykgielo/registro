<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Look of a rental category tile. The site-wide choice is the setting `appearance.category_tile_layout`.
 */
enum CategoryTileLayout: string
{
    case Photo = 'photo';
    case Overlay = 'overlay';
    case Icon = 'icon';

    /** Missing, empty or unknown value is the photo layout. */
    public static function resolve(?string $value): self
    {
        return self::tryFrom((string) $value) ?? self::Photo;
    }

    /** @return array<string, string> value => label, for the panel */
    public static function options(): array
    {
        return array_column(array_map(fn (self $layout): array => [$layout->value, $layout->label()], self::cases()), 1, 0);
    }

    /** @return array<string, string> value => description, for the panel */
    public static function descriptions(): array
    {
        return array_column(array_map(fn (self $layout): array => [$layout->value, $layout->description()], self::cases()), 1, 0);
    }

    public function label(): string
    {
        return match ($this) {
            self::Photo => 'Zdjęcie nad nazwą',
            self::Overlay => 'Nazwa na zdjęciu',
            self::Icon => 'Ikona',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Photo => 'Zdjęcie, pod nim nazwa, liczba produktów i cena „od”. Kafel przejmuje styl kafelków produktów.',
            self::Overlay => 'Nazwa i cena leżą na przyciemnionym zdjęciu.',
            self::Icon => 'Bez zdjęć: ikona wybrana w kategorii. W pozostałych układach ikona pojawia się sama, gdy brakuje zdjęcia.',
        };
    }
}
