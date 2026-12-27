{{--
    One category tile. All content comes from CategoryTileData; it is a .product-card, so the four styles,
    themes, hover and focus of resources/css/product-card.css apply. Layouts: resources/css/category-card.css.

    Props: tile, layout (CategoryTileLayout: photo, overlay, icon), headingLevel, showCount, showPrice.
    style and theme are inherited from x-category-grid / x-product-grid.
--}}
@aware([
    'style' => null,
    'theme' => 'light',
])

@props([
    'tile',
    'layout' => null,
    'style' => null,
    'theme' => 'light',
    'headingLevel' => 'h2',
    'showCount' => true,
    'showPrice' => true,
])

@php
    $cardStyle = $style instanceof \App\Enums\ProductCardStyle
        ? $style
        : app(\App\Support\Settings\SettingsManager::class)->productCardStyle();
    $cardTheme = $theme === 'dark' ? 'dark' : 'light';
    $cardLayout = $layout instanceof \App\Enums\CategoryTileLayout
        ? $layout
        : \App\Enums\CategoryTileLayout::resolve(is_string($layout) ? $layout : null);
    $isPhoto = $cardLayout === \App\Enums\CategoryTileLayout::Photo;
    $isIcon = $cardLayout === \App\Enums\CategoryTileLayout::Icon;
    $tag = in_array($headingLevel, ['h2', 'h3', 'h4'], true) ? $headingLevel : 'h2';
    $count = trans_choice('storefront.category_tile.count', $tile->count);
    $price = [
        'amount' => $tile->minPrice,
        'prefix' => __('storefront.card.from'),
        'unit' => __('storefront.card.gross_per_day'),
        'onRequest' => $tile->minPrice === null,
    ];
@endphp

<article {{ $attributes->class([
    'product-card',
    'product-card--'.$cardStyle->value,
    'product-card--'.$cardTheme,
    'product-card--linked',
    'product-card--category',
    'product-card--category-'.$cardLayout->value,
]) }}>
    @if($isIcon)
        <span class="category-card__icon" aria-hidden="true"><x-dynamic-component :component="$tile->iconComponent" /></span>
    @else
        {{-- The photo is decoration: the tile's name is the category name --}}
        <div @class([
            'product-card__photo',
            'product-card__photo--cutout' => $tile->photoUrl !== null && $tile->photoIsCutout,
            'product-card__photo--empty' => $tile->photoUrl === null,
        ])>
            @if($tile->photoUrl !== null)
                <img class="product-card__image" src="{{ $tile->photoUrl }}" alt="" loading="lazy" decoding="async">
            @else
                <x-dynamic-component :component="$tile->iconComponent" class="category-card__placeholder" aria-hidden="true" />
            @endif
        </div>
    @endif

    <div @class(['product-card__head' => $isPhoto, 'category-card__band' => ! $isPhoto && ! $isIcon, 'category-card__body' => $isIcon])>
        <{{ $tag }} class="product-card__title">
            <a class="product-card__link" href="{{ $tile->url }}"><span class="product-card__model">{{ $tile->name }}</span></a>
        </{{ $tag }}>
        {{-- photo layout: shown only on a narrow grid, where the "in our range" row is hidden --}}
        @if($showCount)<p class="category-card__count">{{ $count }}</p>@endif
        @if($showPrice && $cardLayout === \App\Enums\CategoryTileLayout::Overlay)
            <div class="product-card__price"><x-storefront.price :amount="$price['amount']" :prefix="$price['prefix']" :unit="$price['unit']" :on-request="$price['onRequest']" /></div>
        @endif
    </div>

    @if($isPhoto)
        {{-- Always present: one of the four subgrid rows --}}
        <div class="product-card__specs">
            @if($showCount)
                <ul class="product-card__spec-list">
                    <li class="product-card__spec">
                        <span class="product-card__spec-label">{{ __('storefront.category_tile.offer_label') }}</span>
                        <span class="product-card__spec-value">{{ $count }}</span>
                    </li>
                </ul>
            @endif
        </div>

        <div class="product-card__foot">
            <div class="product-card__price">@if($showPrice)<x-storefront.price :amount="$price['amount']" :prefix="$price['prefix']" :unit="$price['unit']" :on-request="$price['onRequest']" />@endif</div>
            <x-storefront.card-action :label="__('storefront.category_tile.browse')" />
        </div>
    @elseif($isIcon)
        <div class="category-card__foot">
            <div class="product-card__price">@if($showPrice)<x-storefront.price :amount="$price['amount']" :prefix="$price['prefix']" :unit="$price['unit']" :on-request="$price['onRequest']" />@endif</div>
            <span class="category-card__go" aria-hidden="true"><x-storefront.card-arrow /></span>
        </div>
    @endif
</article>
