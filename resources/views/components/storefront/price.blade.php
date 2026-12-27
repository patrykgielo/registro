{{-- Price block of a storefront tile (product and category). Goes inside .product-card__price. --}}
@props([
    'amount' => null,
    'unit' => null,
    'prefix' => null,
    'longRate' => null,
    'onRequest' => false,
])

@if($onRequest)
    <p class="product-card__on-request">{{ __('storefront.card.on_request') }}</p>
@else
    @if($amount !== null)
        <p class="product-card__amount-line">
            @if($prefix !== null)<span class="product-card__prefix">{{ $prefix }}</span>@endif
            <span class="product-card__amount">{{ $amount }}</span>
            @if($unit !== null)<span class="product-card__unit">{{ $unit }}</span>@endif
        </p>
    @endif
    @if($longRate !== null)
        <p class="product-card__long-rate">{{ $longRate['prefix'] }} <span>{{ $longRate['amount'] }}</span> {{ $longRate['suffix'] }}</p>
    @endif
@endif
