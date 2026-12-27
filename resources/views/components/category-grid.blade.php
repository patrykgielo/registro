{{--
    Grid of category tiles on top of x-product-grid.

    Props: tiles (CategoryTileData), layout, columns (2|3|4, a maximum), style (null = site setting),
    theme, surface, headingLevel, showCount, showPrice.
--}}
@props([
    'tiles',
    'layout' => null,
    'columns' => 4,
    'style' => null,
    'theme' => 'light',
    'surface' => false,
    'headingLevel' => 'h2',
    'showCount' => true,
    'showPrice' => true,
])

@php
    // Resolved once here, not once per tile.
    $cardStyle = $style instanceof \App\Enums\ProductCardStyle
        ? $style
        : app(\App\Support\Settings\SettingsManager::class)->productCardStyle();
    $cardLayout = $layout instanceof \App\Enums\CategoryTileLayout
        ? $layout
        : \App\Enums\CategoryTileLayout::resolve(is_string($layout) ? $layout : null);
@endphp

<x-product-grid
    list-tag="ul"
    :style="$cardStyle"
    :theme="$theme"
    :columns="$columns"
    :surface="$surface"
    {{ $attributes->class(['category-grid', 'category-grid--'.$cardLayout->value]) }}
>
    @foreach($tiles as $tile)
        <li><x-category-card :tile="$tile" :layout="$cardLayout" :heading-level="$headingLevel" :show-count="$showCount" :show-price="$showPrice" /></li>
    @endforeach
</x-product-grid>
