<?php

declare(strict_types=1);

namespace App\Filament\Sections;

use App\Enums\ServiceType;

/**
 * The five editors that hold sections, and which block types the PUBLIC page of each one prints.
 *
 * Pages, posts, promotions and portfolio entries share one block dispatcher
 * (`components/cms/partials/builder-blocks.blade.php`); the product page has its own, shorter lists. A card
 * is offered only when the page would actually show the section - `SectionRenderedTypesTest` renders every
 * type and compares.
 */
enum SectionEditor: string
{
    case Page = 'page';
    case Post = 'post';
    case Promotion = 'promotion';
    case Portfolio = 'portfolio';
    case Product = 'product';

    /** Every type of `BuilderBlocks::allBlocks()`. */
    private const CMS_TYPES = [
        'text_block', 'image', 'gallery', 'video', 'quote', 'cta', 'two_columns', 'three_columns',
        'hero', 'content_grid', 'category_tiles', 'product_tabs', 'inquiry_form', 'feature_list', 'cta_banner', 'custom_html',
    ];

    /** `services/show.blade.php`, rental branch */
    private const RENTAL_PRODUCT_TYPES = ['text_block', 'content_grid', 'image'];

    /** `services/show.blade.php`, time slot branch */
    private const TIME_SLOT_PRODUCT_TYPES = ['text_block', 'content_grid', 'image', 'quote', 'cta', 'service_features'];

    /**
     * @param  string|null  $variant  the service type (Product); unused elsewhere
     * @return array<int, string>
     */
    public function renderedTypes(?string $variant = null): array
    {
        return match (true) {
            $this === self::Product && $variant === ServiceType::TimeSlot->value => self::TIME_SLOT_PRODUCT_TYPES,
            // A product without a chosen type yet gets the smaller set.
            $this === self::Product => self::RENTAL_PRODUCT_TYPES,
            default => self::CMS_TYPES,
        };
    }

    public function renders(string $type, ?string $variant = null): bool
    {
        return in_array($type, $this->renderedTypes($variant), true);
    }
}
