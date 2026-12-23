<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Look of the storefront product tile (`x-product-grid` + `x-product-card`). The site-wide choice is the
 * setting `appearance.product_card_style`; a "Siatka treści" block may override it.
 */
enum ProductCardStyle: string
{
    case Soft = 'soft';
    case Technical = 'technical';
    case Catalog = 'catalog';
    case Industrial = 'industrial';

    /** Missing, empty or unknown value is the soft style. */
    public static function resolve(?string $value): self
    {
        return self::tryFrom((string) $value) ?? self::Soft;
    }

    /** @return array<string, string> value => label, for the panel */
    public static function options(): array
    {
        return array_column(array_map(fn (self $style): array => [$style->value, $style->label()], self::cases()), 1, 0);
    }

    /** @return array<string, string> value => description, for the panel */
    public static function descriptions(): array
    {
        return array_column(array_map(fn (self $style): array => [$style->value, $style->description()], self::cases()), 1, 0);
    }

    public function label(): string
    {
        return match ($this) {
            self::Soft => 'Miękki',
            self::Technical => 'Techniczny',
            self::Catalog => 'Katalogowy',
            self::Industrial => 'Budowlany',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Soft => 'Zaokrąglone rogi, cień i parametry na szarym panelu; po najechaniu kafelek się unosi, a zdjęcie lekko przybliża.',
            self::Technical => 'Proste rogi, wspólne linie zamiast odstępów i tabela parametrów z kaucją; po najechaniu pojawia się ramka, a strzałka wypełnia się kolorem marki.',
            self::Catalog => 'Bez ramki, z kwadratowym zdjęciem i dwiema kolumnami na telefonie; po najechaniu nazwa się podkreśla, a tło zdjęcia ciemnieje.',
            self::Industrial => 'Ciemny panel i pas przycisku na całą szerokość; po najechaniu pas wypełnia się kolorem marki.',
        };
    }

    /** How many spec rows the tile shows when the seller starred nothing and added no points. */
    public function defaultParameterCount(): int
    {
        return match ($this) {
            self::Soft, self::Catalog => 2,
            self::Technical, self::Industrial => 3,
        };
    }

    public function showsDeposit(): bool
    {
        return $this === self::Technical;
    }
}
