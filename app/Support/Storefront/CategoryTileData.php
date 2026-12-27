<?php

declare(strict_types=1);

namespace App\Support\Storefront;

/** Everything one category tile prints; built in bulk by {@see CategoryTiles}. */
final readonly class CategoryTileData
{
    public function __construct(
        public int $id,
        public string $url,
        public string $name,
        public int $count,
        /** Formatted like the product card; null = price on request. */
        public ?string $minPrice,
        public ?string $photoUrl,
        public bool $photoIsCutout,
        /** An existing `heroicon-o-*` component. */
        public string $iconComponent,
    ) {}
}
