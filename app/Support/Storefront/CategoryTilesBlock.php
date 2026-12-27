<?php

declare(strict_types=1);

namespace App\Support\Storefront;

use App\Enums\CategoryTileLayout;
use App\Enums\ProductCardStyle;
use App\Support\Cms\SectionTone;
use Illuminate\Support\Collection;

/** Everything the "Kategorie" block (`category_tiles`) prints. */
final readonly class CategoryTilesBlock
{
    private const DEFAULT_COLUMNS = 4;

    /** @param  Collection<int, CategoryTileData>  $tiles */
    public function __construct(
        public ?string $heading,
        public ?string $subheading,
        public Collection $tiles,
        public CategoryTileLayout $layout,
        /** 2, 3 or 4 */
        public int $columns,
        public bool $showCount,
        public bool $showPrice,
        public ?string $catalogueUrl,
        public ProductCardStyle $style,
        public SectionTone $tone,
    ) {}

    /**
     * Null = render nothing.
     *
     * @param  array<string, mixed>  $data  block data, untrusted
     */
    public static function fromData(array $data): ?self
    {
        $organization = CategoryBlockData::organization();

        if ($organization === null) {
            return null;
        }

        $layout = CategoryTileLayout::resolve(CategoryBlockData::text($data['layout'] ?? null));
        $tiles = CategoryTiles::forTenant($organization, $layout, CategoryBlockData::pickedIds($data));

        if ($tiles->isEmpty()) {
            return null;
        }

        $columns = $data['columns'] ?? null;

        return new self(
            heading: CategoryBlockData::text($data['heading'] ?? null),
            subheading: CategoryBlockData::text($data['subheading'] ?? null),
            tiles: $tiles,
            layout: $layout,
            columns: is_numeric($columns) && in_array((int) $columns, [2, 3, 4], true) ? (int) $columns : self::DEFAULT_COLUMNS,
            showCount: CategoryBlockData::flag($data['show_count'] ?? null),
            showPrice: CategoryBlockData::flag($data['show_price'] ?? null),
            catalogueUrl: CategoryBlockData::flag($data['show_catalogue_link'] ?? null) ? route('rental.index') : null,
            style: ProductGridStyle::forBlock($data),
            tone: SectionTone::forBlock($data),
        );
    }
}
