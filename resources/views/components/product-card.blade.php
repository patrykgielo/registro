{{--
    One product tile. All content comes from ProductCardData; the look is in resources/css/product-card.css.

    Props: service, availableQuantity (null = unknown), showQuantity (the customer picked one of several
    branches, so the count may be printed), linked (false: no link and no button, e.g. inside a <label>),
    headingLevel.
    style and theme are inherited from x-product-grid.
--}}
@aware([
    'style' => null,
    'theme' => 'light',
    'showQuantity' => false,
])

@props([
    'service',
    'style' => null,
    'theme' => 'light',
    'showQuantity' => false,
    'availableQuantity' => null,
    'linked' => true,
    'headingLevel' => 'h3',
])

@php
    // instanceof: @aware also sees a `style="…"` attribute of any outer component.
    $cardStyle = $style instanceof \App\Enums\ProductCardStyle
        ? $style
        : app(\App\Support\Settings\SettingsManager::class)->productCardStyle();
    $cardTheme = $theme === 'dark' ? 'dark' : 'light';
    $card = \App\Support\Storefront\ProductCardData::fromService($service, $cardStyle);
    $tag = in_array($headingLevel, ['h2', 'h3', 'h4'], true) ? $headingLevel : 'h3';

    $stock = match (true) {
        $availableQuantity === null => null,
        $availableQuantity <= 0 => ['out', __('services.index.unavailable')],
        (bool) $showQuantity => ['in', __('services.index.available_qty', ['count' => $availableQuantity])],
        default => null,
    };
@endphp

<article {{ $attributes->class([
    'product-card',
    'product-card--'.$cardStyle->value,
    'product-card--'.$cardTheme,
    'product-card--linked' => $linked,
]) }}>
    <div @class([
        'product-card__photo',
        'product-card__photo--cutout' => $card->photoIsCutout,
        'product-card__photo--empty' => $card->photoUrl === null,
    ])>
        @if($card->photoUrl !== null)
            <img class="product-card__image" src="{{ $card->photoUrl }}" alt="{{ $service->name }}" loading="lazy" decoding="async">
        @else
            <svg class="product-card__placeholder" aria-hidden="true" width="44" height="44" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linejoin="round"><path d="M12 3l8 4.5v9L12 21l-8-4.5v-9L12 3z"></path><path d="M4 7.5l8 4.5 8-4.5"></path><path d="M12 12v9"></path></svg>
        @endif

        @if($card->isFeatured)
            <span class="product-card__badge">{{ __('storefront.card.featured') }}</span>
        @endif

        @if($stock !== null)
            <span class="product-card__stock product-card__stock--{{ $stock[0] }}">{{ $stock[1] }}</span>
        @endif
    </div>

    <div class="product-card__head">
        <{{ $tag }} class="product-card__title">
            @if($linked)<a class="product-card__link" href="{{ $card->url }}">@endif
                @if($card->kind !== null)<span class="product-card__kind">{{ $card->kind }}</span>@endif
                <span class="product-card__model">{{ $card->model }}</span>
            @if($linked)</a>@endif
        </{{ $tag }}>
    </div>

    {{-- Always present: the four children are the four subgrid rows of a tile --}}
    <div class="product-card__specs">
        {{-- Both at once when the only row is the deposit: it must not hide the description --}}
        @if($card->excerpt !== null)
            <p class="product-card__excerpt">{{ $card->excerpt }}</p>
        @endif

        @if($card->rows !== [])
            <ul class="product-card__spec-list">
                @foreach($card->rows as $row)
                    <li class="product-card__spec">
                        @if($row['label'] !== null)<span class="product-card__spec-label">{{ $row['label'] }}</span>@endif
                        <span class="product-card__spec-value">{{ $row['value'] }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>

    <div class="product-card__foot">
        <div class="product-card__price">
            @if($card->onRequest)
                <p class="product-card__on-request">{{ __('storefront.card.on_request') }}</p>
            @else
                @if($card->priceAmount !== null)
                    <p class="product-card__amount-line">
                        @if($card->pricePrefix !== null)<span class="product-card__prefix">{{ $card->pricePrefix }}</span>@endif
                        <span class="product-card__amount">{{ $card->priceAmount }}</span>
                        @if($card->priceUnit !== null)<span class="product-card__unit">{{ $card->priceUnit }}</span>@endif
                    </p>
                @endif
                @if($card->longRate !== null)
                    <p class="product-card__long-rate">{{ $card->longRate['prefix'] }} <span>{{ $card->longRate['amount'] }}</span> {{ $card->longRate['suffix'] }}</p>
                @endif
            @endif
        </div>

        @if($linked)
            {{-- Decorative: the heading link is stretched over the whole tile --}}
            <div class="product-card__action">
                <span class="product-card__button" aria-hidden="true">
                    <span class="product-card__arrow"><svg width="18" height="18" viewBox="0 0 18 18" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="M3.5 9h11"></path><path d="M10 4.5L14.5 9 10 13.5"></path></svg></span>
                    <span class="product-card__button-text">{{ __('storefront.card.details') }}</span>
                </span>
            </div>
        @endif
    </div>
</article>
