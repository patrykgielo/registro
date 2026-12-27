{{-- Visual button of a linked tile. Decorative: the heading link is stretched over the whole tile. --}}
@props(['label'])

<div class="product-card__action">
    <span class="product-card__button" aria-hidden="true">
        <span class="product-card__arrow"><x-storefront.card-arrow /></span>
        <span class="product-card__button-text">{{ $label }}</span>
    </span>
</div>
