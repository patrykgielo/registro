<?php

declare(strict_types=1);

namespace App\Support\Storefront;

use App\Models\Organization;
use App\Models\RentalCategory;
use App\Support\Cms\SectionTone;
use App\Support\ContentGrid\ServiceGridQuery;
use App\Support\TenantFeature;

/** Everything the "Zapytaj o sprzęt" block (`inquiry_form`) prints, in the same number of queries for any catalogue. */
final readonly class InquiryFormBlock
{
    /** With more products the form drops the list: it is no help on a phone and weighs down every page. */
    public const MAX_PRODUCTS = 200;

    /**
     * @param  array<string, array<int, string>>  $productGroups  category name => [service id => name]
     */
    public function __construct(
        public ?string $heading,
        public ?string $subheading,
        public SectionTone $tone,
        public bool $showContact,
        public ?ContactDetails $contact,
        public array $productGroups,
    ) {}

    /**
     * Null = render nothing.
     *
     * @param  array<string, mixed>  $data  block data, untrusted
     */
    public static function fromData(array $data): ?self
    {
        $organization = TenantFeature::currentTenant();

        if (! $organization?->receivesInquiries()) {
            return null;
        }

        $showContact = CategoryBlockData::flag($data['show_contact'] ?? null);

        return new self(
            heading: CategoryBlockData::text($data['heading'] ?? null),
            subheading: CategoryBlockData::text($data['subheading'] ?? null),
            tone: SectionTone::forBlock($data),
            showContact: $showContact,
            contact: $showContact ? ContactDetails::current() : null,
            productGroups: self::productGroups($organization),
        );
    }

    /** @return array<string, array<int, string>> */
    private static function productGroups(Organization $organization): array
    {
        $products = ServiceGridQuery::base($organization)
            ->orderBy('services.sort_order')
            ->orderBy('services.name')
            ->orderBy('services.id')
            ->limit(self::MAX_PRODUCTS + 1)
            ->toBase()
            ->get(['services.id', 'services.name', 'services.rental_category_id']);

        if ($products->isEmpty() || $products->count() > self::MAX_PRODUCTS) {
            return [];
        }

        $byCategory = $products->groupBy(fn (object $product): int => (int) $product->rental_category_id);
        $groups = [];

        CategoryTiles::activeCategories($organization)->each(function (RentalCategory $category) use ($byCategory, &$groups): void {
            foreach ($byCategory->pull($category->id, []) as $product) {
                $groups[(string) $category->name][$product->id] = (string) $product->name;
            }
        });

        // Left over: no category, or one the site does not show.
        foreach ($byCategory->flatten(1) as $product) {
            $groups[__('services.inquiry.other_products')][$product->id] = (string) $product->name;
        }

        return $groups;
    }
}
