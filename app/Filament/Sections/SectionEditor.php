<?php

declare(strict_types=1);

namespace App\Filament\Sections;

use App\Enums\PageLayout;
use App\Enums\ServiceType;

/**
 * The five editors that hold sections, and which block types the PUBLIC page of each one prints.
 *
 * The storefront has more than one block dispatcher and some drop types silently (the home layout, the
 * product page). A card is offered only when the page would actually show the section. Keep this in step
 * with the Blade dispatchers - `SectionRenderedTypesTest` renders every type and compares.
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
        'hero', 'content_grid', 'feature_list', 'cta_banner', 'custom_html',
    ];

    /** `components/cms/layouts/home.blade.php` */
    private const HOME_LAYOUT_TYPES = ['hero', 'content_grid', 'feature_list', 'cta_banner', 'text_block', 'custom_html'];

    /** `services/show.blade.php`, rental branch */
    private const RENTAL_PRODUCT_TYPES = ['text_block', 'content_grid', 'image'];

    /** `services/show.blade.php`, time slot branch */
    private const TIME_SLOT_PRODUCT_TYPES = ['text_block', 'content_grid', 'image', 'quote', 'cta', 'service_features'];

    /**
     * @param  string|null  $variant  the page layout (Page) or the service type (Product); unused elsewhere
     * @return array<int, string>
     */
    public function renderedTypes(?string $variant = null): array
    {
        return match (true) {
            $this === self::Page && $variant === PageLayout::HOME->value => self::HOME_LAYOUT_TYPES,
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
