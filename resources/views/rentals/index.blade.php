{{--
    /wypozyczalnia: search over the whole catalogue and the category tiles.
    Modes (RentalController::index): search results; every product as a list (?all=1); tiles (+ products
    without a category); a tenant without categories gets the product list.
--}}
@extends('layouts.app')

@push('head')
    <link rel="canonical" href="{{ $canonicalUrl }}">
    @if($robots)
        <meta name="robots" content="{{ $robots }}">
    @endif
    @if($schemaBreadcrumbs)
        <script type="application/ld+json">{!! $schemaBreadcrumbs !!}</script>
    @endif
@endpush

@section('content')

@php
    $searching = $listing->isFiltered();
    // Three columns when four would leave one tile alone in the last row.
    $tileColumns = $categoryTotal % 4 === 1 ? 3 : 4;
    $productCount = trans_choice('storefront.category_tile.count', $productTotal);
    $linkClasses = 'inline-flex min-h-11 items-center rounded font-medium text-text-primary underline underline-offset-4 hover:text-text-secondary';
@endphp

<x-layout.section spacing="none" class="pt-8 pb-12 md:pt-12 md:pb-16">
    <h1 class="break-words text-3xl font-bold tracking-tight text-text-primary md:text-4xl">{{ __('rentals.index.title') }}</h1>

    @if($productTotal > 0)
        <p class="mt-2 text-text-secondary">
            {{ $categoryTotal > 0
                ? __('rentals.index.summary', ['products' => $productCount, 'categories' => trans_choice('rentals.index.categories_count', $categoryTotal)])
                : $productCount }}
        </p>

        {{-- The full list has its own search, sorting and "free today" bar below --}}
        @unless($listing->all)
        <form method="get" action="{{ route('rental.index') }}" role="search" class="mt-6 flex max-w-2xl items-end gap-2">
            <x-storefront.search-field
                name="q"
                id="catalogue-search"
                :label="__('rentals.index.search_label')"
                :value="$listing->search"
                :clear-url="route('rental.index')"
                class="flex-1 [&_input]:h-13 [&_input]:rounded-xl [&_input]:border-text-muted"
            />
            {{-- brand-fill / brand-on-fill keep the label readable on any brand colour --}}
            <button type="submit" class="flex h-13 min-w-13 shrink-0 cursor-pointer items-center justify-center rounded-xl bg-(--brand-fill,var(--color-brand)) px-4 text-sm font-semibold text-(--brand-on-fill,var(--color-text-inverse)) hover:brightness-90 active:brightness-75 sm:px-6">
                <x-heroicon-m-magnifying-glass class="h-5 w-5 sm:hidden" aria-hidden="true" />
                <span class="sr-only sm:not-sr-only">{{ __('rentals.category.submit') }}</span>
            </button>
        </form>
        @endunless
    @endif

    <div class="mt-8">
        @if($listing->all && $productTotal > 0)
            <x-rental.category-toolbar :listing="$listing" />

            <div class="mb-5 mt-6 flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                <h2 class="text-xl font-semibold text-text-primary">{{ __('rentals.index.all_title') }}</h2>
                @if($categoryTotal > 0)
                    <a href="{{ route('rental.index') }}" class="{{ $linkClasses }}">{{ __('rentals.index.back_to_categories') }}</a>
                @endif
            </div>

            @if($services->isNotEmpty())
                <x-product-grid :services="$services" :availability="$availability" />
                <x-storefront.pagination :paginator="$services" />
            @else
                <p class="text-text-secondary">{{ __('rentals.category.no_results_title') }}</p>
            @endif
        @elseif($searching)
            <div class="mb-5 flex flex-wrap items-center justify-between gap-x-4 gap-y-1">
                <div class="min-w-0">
                    <h2 class="text-xl font-semibold text-text-primary [overflow-wrap:anywhere]">
                        @if($listing->search === null)
                            {{ __('rentals.category.available_today') }}
                        @elseif($services->total() > 0)
                            {{ __('rentals.index.results_for', ['query' => $listing->search]) }}
                        @else
                            {{ __('rentals.index.no_results_title', ['query' => $listing->search]) }}
                        @endif
                    </h2>
                    <p class="text-sm text-text-muted">
                        @if($services->total() > 0)
                            {{ trans_choice('storefront.category_tile.count', $services->total()) }}
                        @elseif($listing->search === null)
                            {{ __('rentals.category.no_results_title') }}
                        @else
                            {{ $tiles->isNotEmpty() ? __('rentals.index.no_results_text') : __('rentals.index.no_results_text_plain') }}
                        @endif
                    </p>
                </div>
                <a href="{{ route('rental.index') }}" class="{{ $linkClasses }}">
                    {{ $categoryTotal > 0 ? __('rentals.index.back_to_categories') : __('rentals.index.show_all') }}
                </a>
            </div>

            @if($services->isNotEmpty())
                <x-product-grid :services="$services" :availability="$availability" />
                <x-storefront.pagination :paginator="$services" />
            @elseif($tiles->isNotEmpty())
                <x-category-grid :tiles="$tiles" :layout="$tileLayout" :columns="$tileColumns" heading-level="h3" class="mt-8" />
            @endif
        @elseif($tiles->isNotEmpty())
            <x-category-grid :tiles="$tiles" :layout="$tileLayout" :columns="$tileColumns" heading-level="h2" />

            {{-- The way to every counted product: beyond the 24 below and those of a switched-off category --}}
            <p class="mt-6">
                <a href="{{ route('rental.index', ['all' => 1]) }}" class="{{ $linkClasses }}">{{ __('rentals.index.all_products', ['count' => $productTotal]) }}</a>
            </p>

            @if($otherProducts?->isNotEmpty())
                <h2 class="mb-5 mt-12 text-2xl font-bold tracking-tight text-text-primary">{{ __('rentals.index.other_products') }}</h2>
                <x-product-grid :services="$otherProducts" :availability="$availability" />
            @endif
        @elseif($services?->isNotEmpty())
            <h2 class="sr-only">{{ __('rentals.index.products') }}</h2>
            <x-product-grid :services="$services" :availability="$availability" />
            <x-storefront.pagination :paginator="$services" />
        @else
            <div class="mx-auto max-w-md py-16 text-center">
                <x-heroicon-o-archive-box class="mx-auto mb-4 h-16 w-16 text-text-muted" aria-hidden="true" />
                <h2 class="mb-2 text-xl font-semibold text-text-primary">{{ __('rentals.index.empty_title') }}</h2>
                <p class="text-text-secondary">{{ __('rentals.index.empty_text') }}</p>
            </div>
        @endif
    </div>
</x-layout.section>

@endsection
