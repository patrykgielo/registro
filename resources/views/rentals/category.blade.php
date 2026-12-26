@extends('layouts.app')

@push('head')
    <link rel="canonical" href="{{ $canonicalUrl }}">
    @if($robots)
        <meta name="robots" content="{{ $robots }}">
    @endif
    @if($schemaBreadcrumbs)
        <script type="application/ld+json">{!! $schemaBreadcrumbs !!}</script>
    @endif
    @if($schemaCollection)
        <script type="application/ld+json">{!! $schemaCollection !!}</script>
    @endif
@endpush

@section('content')

{{-- Breadcrumbs --}}
<x-layout.container class="pt-4">
    <nav class="text-sm text-text-muted" aria-label="{{ __('rentals.category.breadcrumb_label') }}">
        <ol class="flex items-center gap-x-2 flex-wrap">
            @foreach($breadcrumbs as $crumb)
                <li class="flex items-center gap-2 min-w-0">
                    @if($loop->last)
                        <span class="py-1 text-text-primary font-medium break-words min-w-0" aria-current="page">{{ $crumb['name'] }}</span>
                    @else
                        @if($crumb['url'])
                            <a href="{{ $crumb['url'] }}" class="inline-flex items-center rounded hover:text-text-primary transition-colors">{{ $crumb['name'] }}</a>
                        @else
                            <span>{{ $crumb['name'] }}</span>
                        @endif
                        <x-heroicon-m-chevron-right class="h-4 w-4 shrink-0" aria-hidden="true" />
                    @endif
                </li>
            @endforeach
        </ol>
    </nav>
</x-layout.container>

{{-- Sidebar + content --}}
<x-layout.section spacing="none" class="pt-4 pb-12 md:pb-16">
    {{-- Stacked below lg: in a row the full-width pills squeeze the product column to nothing --}}
    <div class="flex flex-col lg:flex-row lg:gap-12 lg:items-start">

        {{-- Sidebar: category list, lg+ --}}
        <aside
            class="hidden lg:block lg:w-56 xl:w-64 shrink-0 sticky top-20"
            aria-label="{{ __('rentals.categories_label') }}"
        >
            <div class="rounded-xl border border-border bg-surface-raised shadow-xs overflow-hidden">
                <div class="px-4 py-3 border-b border-border">
                    <p class="text-xs font-semibold text-text-muted uppercase tracking-wider">
                        {{ __('rentals.categories') }}
                    </p>
                </div>
                <nav aria-label="{{ __('rentals.categories_label') }}">
                    <ul role="list">
                        @foreach($allCategories as $cat)
                            @php $isActive = $cat->id === $category->id; @endphp
                            <li>
                                {{-- Inset focus ring: the card clips the global outer one --}}
                                <a
                                    href="{{ route('rental.category', $cat) }}"
                                    @class([
                                        'flex items-center gap-2 px-4 py-2.5 text-sm transition-colors focus-visible:shadow-[inset_0_0_0_2px_var(--color-brand)]!',
                                        'bg-brand-subtle text-brand font-semibold' => $isActive,
                                        'text-text-secondary hover:text-text-primary hover:bg-surface-sunken' => ! $isActive,
                                    ])
                                    @if($isActive) aria-current="page" @endif
                                >
                                    <x-dynamic-component
                                        :component="'heroicon-m-' . ($cat->icon ?: 'archive-box')"
                                        class="h-4 w-4 shrink-0 {{ $isActive ? 'text-brand' : 'text-text-muted' }}"
                                        aria-hidden="true"
                                    />
                                    <span class="truncate">{{ $cat->name }}</span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </nav>
            </div>
        </aside>

        {{-- Category pills, below lg --}}
        <nav class="lg:hidden -mx-4 sm:-mx-6 mb-4" aria-label="{{ __('rentals.categories_label') }}">
            {{-- Vertical padding leaves room for the focus ring inside the scroller --}}
            <ul class="flex items-center gap-2 overflow-x-auto px-4 sm:px-6 py-1.5 scrollbar-hide" role="list">
                @foreach($allCategories as $cat)
                    @php $isActive = $cat->id === $category->id; @endphp
                    <li class="shrink-0">
                        <a
                            href="{{ route('rental.category', $cat) }}"
                            @class([
                                'inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full text-sm font-medium transition-colors',
                                'bg-brand text-text-inverse' => $isActive,
                                'bg-surface-raised border border-border text-text-secondary hover:text-text-primary hover:border-border-strong' => ! $isActive,
                            ])
                            @if($isActive) aria-current="page" @endif
                        >
                            @if($cat->icon)
                                <x-dynamic-component
                                    :component="'heroicon-m-' . $cat->icon"
                                    class="h-3.5 w-3.5"
                                    aria-hidden="true"
                                />
                            @endif
                            {{ $cat->name }}
                        </a>
                    </li>
                @endforeach
            </ul>
        </nav>

        <div class="w-full lg:flex-1 min-w-0">

            {{-- Heading --}}
            <div class="mb-6">
                <div class="flex items-center gap-3 mb-1">
                    @if($category->icon)
                        <div
                            class="flex items-center justify-center w-10 h-10 rounded-xl bg-brand-subtle text-brand shrink-0"
                            aria-hidden="true"
                        >
                            <x-dynamic-component :component="'heroicon-m-' . $category->icon" class="h-5 w-5" />
                        </div>
                    @endif
                    <h1 class="min-w-0 break-words text-2xl md:text-3xl font-bold text-text-primary tracking-tight">
                        {{ $category->name }}
                    </h1>
                </div>
                @if($category->description)
                    <p class="max-w-3xl text-text-secondary mt-2 leading-relaxed">
                        {{ $category->description }}
                    </p>
                @endif
            </div>

            @if($showToolbar)
                <x-rental.category-toolbar :category="$category" :listing="$listing" class="mb-4" />
            @endif

            @if($listing->isFiltered())
                <div class="mb-4 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                    <span class="text-text-muted">{{ __('rentals.category.active_filters') }}</span>
                    <ul class="flex flex-wrap gap-2 min-w-0" role="list">
                        @if($listing->search !== null)
                            <li class="min-w-0 rounded-lg border border-border bg-surface-sunken px-3 py-1 text-text-primary [overflow-wrap:anywhere]">
                                {{ __('rentals.category.filter_search', ['query' => $listing->search]) }}
                            </li>
                        @endif
                        @if($listing->onlyAvailable)
                            <li class="rounded-lg border border-border bg-surface-sunken px-3 py-1 text-text-primary">
                                {{ __('rentals.category.available_today') }}
                            </li>
                        @endif
                    </ul>
                    {{-- With no results the empty state below carries the clear action, unless the category is empty --}}
                    @if($services->total() > 0 || $categoryTotal === 0)
                        <a href="{{ route('rental.category', $category) }}" class="inline-flex items-center rounded font-medium text-text-primary underline underline-offset-4 hover:text-text-secondary">
                            {{ __('rentals.category.clear') }}
                        </a>
                    @endif
                </div>
            @endif

            @if($services->isNotEmpty())
                <p class="mb-4 text-sm text-text-muted">
                    @if($listing->isFiltered())
                        {{ trans_choice('rentals.category.count_filtered', $categoryTotal, ['shown' => $services->total()]) }}
                    @else
                        {{ trans_choice('common.positions', $services->total()) }}
                    @endif
                </p>

                <x-product-grid :services="$services" :availability="$locationAvailability" heading-level="h2" />

                @if($services->hasPages())
                    {{-- The default view draws the current and disabled items shorter than the 44px links --}}
                    <div class="mt-10 [&_[aria-current]>span]:min-h-11 [&_[aria-disabled]>span]:min-h-11 [&_nav>div:first-child>span]:min-h-11">
                        {{ $services->links() }}
                    </div>
                @endif
            @elseif($listing->isFiltered() && $categoryTotal > 0)
                <div class="text-center px-4 py-12 rounded-xl border border-border bg-surface-raised">
                    <x-heroicon-o-magnifying-glass class="h-12 w-12 text-text-muted mx-auto mb-4" aria-hidden="true" />
                    <h2 class="text-lg font-semibold text-text-primary mb-2">{{ __('rentals.category.no_results_title') }}</h2>
                    <p class="text-text-secondary text-sm mb-6">{{ __('rentals.category.no_results_text') }}</p>
                    <div class="flex flex-col sm:flex-row items-center justify-center gap-3">
                        <x-ui.button href="{{ route('rental.category', $category) }}">
                            {{ __('rentals.category.clear') }}
                        </x-ui.button>
                        <x-ui.button variant="secondary" href="{{ route('rental.index') }}">
                            {{ __('rentals.category.catalogue') }}
                        </x-ui.button>
                    </div>
                </div>
            @else
                <div class="text-center px-4 py-16 rounded-xl border border-border bg-surface-raised">
                    <x-heroicon-o-archive-box class="h-14 w-14 text-text-muted mx-auto mb-4" aria-hidden="true" />
                    <h2 class="text-lg font-semibold text-text-primary mb-2">
                        {{ __('rentals.category.empty_title') }}
                    </h2>
                    <p class="text-text-secondary text-sm mb-6">
                        {{ __('rentals.category.empty_text', ['category' => $category->name]) }}
                    </p>
                    <x-ui.button variant="secondary" href="{{ route('rental.index') }}" icon="arrow-left">
                        {{ __('rentals.category.back') }}
                    </x-ui.button>
                </div>
            @endif

            @if($bodyHtml !== null)
                <div class="mt-12 border-t border-border pt-8 break-words prose prose-lg prose-registro prose-under-list">
                    {{-- Sanitised by the controller --}}
                    {!! $bodyHtml !!}
                </div>
            @endif

        </div>
    </div>
</x-layout.section>

@endsection
