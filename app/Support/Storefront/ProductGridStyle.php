<?php

declare(strict_types=1);

namespace App\Support\Storefront;

use App\Enums\ProductCardStyle;
use App\Support\Settings\SettingsManager;

/**
 * Style and colour theme of a product grid. Lists without a block (/wypozyczalnia, /uslugi, category page,
 * booking wizard) use `forBlock([])`, i.e. the site-wide setting.
 */
final class ProductGridStyle
{
    /**
     * The block's own `product_card_style`, else the site setting, else soft. "inherit", empty and
     * unknown block values mean "as on the whole site".
     *
     * @param  array<string, mixed>  $data  "Siatka treści" block data
     */
    public static function forBlock(array $data): ProductCardStyle
    {
        $own = $data['product_card_style'] ?? null;

        return (is_string($own) ? ProductCardStyle::tryFrom($own) : null)
            ?? app(SettingsManager::class)->productCardStyle();
    }

    /**
     * `service_card_variant`: "default" = light, "dark" = dark, anything else follows the section background.
     *
     * @param  array<string, mixed>  $data
     * @return 'light'|'dark'
     */
    public static function themeForBlock(array $data, bool $sectionIsDark): string
    {
        return match ($data['service_card_variant'] ?? 'auto') {
            'default' => 'light',
            'dark' => 'dark',
            default => $sectionIsDark ? 'dark' : 'light',
        };
    }
}
