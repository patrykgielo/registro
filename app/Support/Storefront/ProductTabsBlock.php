<?php

declare(strict_types=1);

namespace App\Support\Storefront;

use App\Enums\ProductCardStyle;
use App\Enums\ServiceType;
use App\Models\RentalCategory;
use App\Models\Service;
use App\Support\Cms\SectionTone;
use App\Support\ContentGrid\ServiceGridCriteria;
use App\Support\ContentGrid\ServiceGridQuery;
use App\Support\Rental\TileAvailability;

/**
 * Everything the "Produkty w zakładkach" block (`product_tabs`) prints, in the same number of queries for one
 * tab as for eight.
 */
final readonly class ProductTabsBlock
{
    public const MAX_TABS = 8;

    public const PER_TAB = [4, 8];

    /**
     * @param  list<ProductTab>  $tabs
     * @param  array<int, int>  $availability  serviceId => quantity free today
     */
    public function __construct(
        public ?string $heading,
        public ?string $subheading,
        public array $tabs,
        public array $availability,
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

        $categories = CategoryTiles::activeCategories($organization, CategoryBlockData::pickedIds($data));

        if ($categories->isEmpty()) {
            return null;
        }

        $criteria = ServiceGridCriteria::fromBlockData(['sort' => $data['sort'] ?? null]);

        // Ids only, of every category at once and in the grid's own order: the first N of each tab come from
        // this one result, so the sorting rules stay in ServiceGridQuery alone.
        $ranked = ServiceGridQuery::builder($criteria, $organization)
            ->where('services.service_type', ServiceType::ItemRental->value)
            ->whereIn('services.rental_category_id', $categories->modelKeys())
            ->select(['services.id', 'services.rental_category_id'])
            ->toBase()
            ->get()
            ->groupBy('rental_category_id');

        $shown = $categories
            ->filter(fn (RentalCategory $category): bool => $ranked->has($category->id))
            ->take(self::MAX_TABS)
            ->values();

        if ($shown->isEmpty()) {
            return null;
        }

        $perTab = (int) (is_numeric($data['per_tab'] ?? null) ? $data['per_tab'] : 0);
        $perTab = in_array($perTab, self::PER_TAB, true) ? $perTab : self::PER_TAB[0];

        $ids = $shown->flatMap(fn (RentalCategory $category) => $ranked->get($category->id)->take($perTab)->pluck('id'));
        $products = ServiceGridQuery::base($organization)->whereIn('services.id', $ids->all())->get()->keyBy('id');

        $tabs = $shown->map(fn (RentalCategory $category): ProductTab => new ProductTab(
            label: (string) $category->name,
            url: route('rental.category', $category->slug),
            products: $ranked->get($category->id)
                ->take($perTab)
                ->map(fn (object $row): ?Service => $products->get($row->id))
                ->filter()
                // publicUrl() reads it: never one category query per tile.
                ->each(fn (Service $service) => $service->setRelation('category', $category))
                ->values(),
        ))->all();

        return new self(
            heading: CategoryBlockData::text($data['heading'] ?? null),
            subheading: CategoryBlockData::text($data['subheading'] ?? null),
            tabs: $tabs,
            availability: app(TileAvailability::class)->for(collect($tabs)->flatMap(fn (ProductTab $tab) => $tab->products)),
            style: ProductGridStyle::forBlock($data),
            tone: SectionTone::forBlock($data),
        );
    }
}
