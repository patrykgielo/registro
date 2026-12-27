{{--
    Grid of product tiles. Two ways to use it:
    - :services (+ :availability, serviceId => quantity) renders a list of x-product-card;
    - without :services the slot is the grid's content (the booking wizard wraps each card in a <label>;
      x-category-grid passes <li> items with listTag="ul").
    Slot content is rendered before this view runs, so anything computed here reaches the cards only
    through the :services path; slotted cards inherit the style/theme passed as attributes (@aware).

    Props: style (ProductCardStyle|null = site setting), theme ('light'|'dark'), columns (2|3|4, a
    maximum: the real count follows the grid's width), headingLevel, linked, animate (ms between
    cards for the scroll reveal), surface (give the frameless catalogue style its own background),
    mobile ("slider": on a phone one row that scrolls sideways, out to the screen edges; --pg-bleed is the
    side padding around the grid, 16px unless set).
--}}
@props([
    'style' => null,
    'theme' => 'light',
    'columns' => 3,
    'services' => null,
    'availability' => [],
    'headingLevel' => 'h3',
    'linked' => true,
    'animate' => null,
    'surface' => false,
    'listTag' => 'div',
    'mobile' => null,
])

@php
    $cardStyle = $style instanceof \App\Enums\ProductCardStyle
        ? $style
        : app(\App\Support\Settings\SettingsManager::class)->productCardStyle();
    $cardTheme = $theme === 'dark' ? 'dark' : 'light';
    $cardColumns = \App\Support\Cms\GridColumns::normalize($columns);

    // Once per grid, never per card. The count appears only when the customer had a choice of branch and
    // made it: a single branch is selected automatically and would put the count on every tile.
    $branches = app(\App\Support\LocationContext::class);
    $showQuantity = $services !== null
        && count($availability) > 0
        && $branches->selectionRequired()
        && $branches->selectedId() !== null;
@endphp

<div {{ $attributes->class([
    'product-grid',
    'product-grid--'.$cardStyle->value,
    'product-grid--'.$cardTheme,
    'product-grid--cols-'.$cardColumns,
    'product-grid--surface' => $surface,
    'product-grid--slider' => $mobile === 'slider',
]) }}>
    @if($services !== null)
        <ul class="product-grid__list" role="list">
            @foreach($services as $service)
                <li class="product-grid__cell" @if($animate !== null) data-animate data-animate-delay="{{ $loop->index * (int) $animate }}" @endif>
                    <x-product-card
                        :service="$service"
                        :style="$cardStyle"
                        :theme="$cardTheme"
                        :show-quantity="$showQuantity"
                        :available-quantity="$availability[$service->id] ?? null"
                        :heading-level="$headingLevel"
                        :linked="$linked"
                    />
                </li>
            @endforeach
        </ul>
    @else
        @if($listTag === 'ul')
            <ul class="product-grid__list" role="list">{{ $slot }}</ul>
        @else
            <div class="product-grid__list">{{ $slot }}</div>
        @endif
    @endif
</div>
