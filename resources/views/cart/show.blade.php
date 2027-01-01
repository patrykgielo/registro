@extends('layouts.app')

@section('content')

{{-- Page header --}}
<x-layout.section spacing="sm" class="bg-surface-sunken">
    <x-layout.container>
        <div class="flex items-center gap-3">
            <h1 class="text-3xl font-bold text-text-primary tracking-tight">
                {{ __('cart.title') }}
            </h1>
            @if($cart->items->count() > 0)
                <span class="inline-flex items-center justify-center h-7 min-w-[1.75rem] px-2 rounded-full bg-brand text-text-inverse text-sm font-semibold tabular-nums"
                      aria-label="{{ trans_choice('common.positions', $cart->items->count()) }}">
                    {{ $cart->items->count() }}
                </span>
            @endif
        </div>
    </x-layout.container>
</x-layout.section>

{{-- Main content --}}
<x-layout.section spacing="default">
    @if($cart->items->count() > 0)
        {{-- Two-column layout: items list + order summary --}}
        <div class="grid grid-cols-1 lg:grid-cols-3 gap-8 items-start">

            {{-- ── Cart items list ── --}}
            <div class="lg:col-span-2 space-y-4">

                @includeWhen($closedBranch !== null, 'cart.partials.branch-closed')

                @if($lineProblems !== [])
                    <x-ui.alert variant="warning" :title="__('cart.blocked_title')">{{ __('cart.blocked') }}</x-ui.alert>
                @endif

                <div class="space-y-4" role="list" aria-label="{{ __('cart.items_list') }}">

                @foreach($cart->items as $item)
                    <article
                        class="rounded-xl border border-border bg-surface-raised shadow-xs overflow-hidden"
                        role="listitem"
                        aria-label="{{ $item->service->name }}"
                    >
                        <div class="flex gap-0 sm:gap-4">

                            {{-- Thumbnail --}}
                            <div class="hidden sm:block w-36 shrink-0 bg-surface-sunken">
                                @if($item->service->featured_image)
                                    <img
                                        src="{{ Storage::url($item->service->featured_image) }}"
                                        alt="{{ $item->service->name }}"
                                        class="w-full h-full object-cover aspect-square"
                                        loading="lazy"
                                        decoding="async"
                                    >
                                @else
                                    <div class="w-full h-full min-h-[144px] flex items-center justify-center">
                                        <x-heroicon-o-photo class="h-10 w-10 text-text-muted" aria-hidden="true" />
                                    </div>
                                @endif
                            </div>

                            {{-- Content --}}
                            <div class="flex-1 p-5 min-w-0">
                                <div class="flex items-start justify-between gap-4">
                                    <div class="min-w-0">
                                        <h2 class="text-base font-semibold text-text-primary truncate">
                                            {{ $item->service->name }}
                                        </h2>

                                        {{-- Rental period --}}
                                        <dl class="mt-1.5 flex flex-wrap gap-x-4 gap-y-1 text-sm text-text-secondary">
                                            <div class="flex items-center gap-1.5">
                                                <x-heroicon-m-calendar-days class="h-4 w-4 text-text-muted shrink-0" aria-hidden="true" />
                                                <dt class="sr-only">{{ __('cart.rental_period') }}</dt>
                                                <dd>
                                                    <time datetime="{{ $item->start_date }}">{{ \Carbon\Carbon::parse($item->start_date)->format('d.m.Y') }}</time>
                                                    <span aria-hidden="true"> – </span>
                                                    <time datetime="{{ $item->end_date }}">{{ \Carbon\Carbon::parse($item->end_date)->format('d.m.Y') }}</time>
                                                </dd>
                                            </div>
                                            <div class="flex items-center gap-1.5">
                                                <x-heroicon-m-clock class="h-4 w-4 text-text-muted shrink-0" aria-hidden="true" />
                                                <dt class="sr-only">{{ __('cart.days_label') }}</dt>
                                                <dd>{{ trans_choice('common.days', $item->rental_days) }}</dd>
                                            </div>
                                        </dl>

                                        {{-- Unit price --}}
                                        <p class="mt-1.5 text-sm text-text-muted" data-line-price>
                                            <span aria-hidden="true">{{ \App\Support\Storefront\RentalLinePrice::breakdown($item) }}</span>
                                            <span class="sr-only">{{ \App\Support\Storefront\RentalLinePrice::spokenBreakdown($item) }}</span>
                                        </p>
                                    </div>

                                    {{-- Total price (top-right) --}}
                                    <div class="shrink-0 text-right">
                                        <span class="text-lg font-bold text-text-primary tabular-nums">
                                            {{ number_format($item->total_price, 2, ',', ' ') }}&nbsp;{{ __('common.currency') }}
                                        </span>
                                    </div>
                                </div>

                                {{-- Why this line keeps the checkout closed (CartService::lineProblems()), or that its price changed --}}
                                @if(isset($lineProblems[$item->id]))
                                    <x-ui.alert variant="warning" class="mt-3" id="line-problem-{{ $item->id }}">{{ $lineProblems[$item->id]->message() }}</x-ui.alert>
                                @elseif(isset($priceChanges[$item->id]))
                                    <x-ui.alert variant="info" role="status" class="mt-3">
                                        {{ __('cart.line.price_changed', ['amount' => __('common.money', ['amount' => number_format($priceChanges[$item->id], 2, ',', ' ')])]) }}
                                    </x-ui.alert>
                                @endif

                                {{-- Quantity + Remove row --}}
                                <div class="mt-4 flex items-center justify-between gap-3">

                                    {{-- Quantity form --}}
                                    <form
                                        action="{{ route('cart.update', $item) }}"
                                        method="POST"
                                        class="flex items-center gap-2"
                                        aria-label="{{ __('cart.change_quantity', ['name' => $item->service->name]) }}"
                                    >
                                        @csrf
                                        @method('PATCH')
                                        <label
                                            for="quantity-{{ $item->id }}"
                                            class="text-sm text-text-secondary"
                                        >
                                            {{ __('cart.quantity') }}
                                        </label>
                                        <input
                                            type="number"
                                            id="quantity-{{ $item->id }}"
                                            name="quantity"
                                            value="{{ $item->quantity }}"
                                            min="1"
                                            step="1"
                                            class="w-16 h-9 px-2 text-sm text-center rounded-lg border border-border bg-surface-raised text-text-primary
                                                   focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand/50
                                                   transition-colors duration-200"
                                            aria-label="{{ __('cart.quantity_pieces', ['name' => $item->service->name]) }}"
                                            @if(isset($lineProblems[$item->id])) aria-describedby="line-problem-{{ $item->id }}" @endif
                                        >
                                        <button
                                            type="submit"
                                            class="h-9 px-3 text-sm font-medium rounded-lg border border-border bg-surface-raised text-text-secondary
                                                   hover:bg-surface-sunken hover:border-border-strong hover:text-text-primary
                                                   focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand/50 focus-visible:ring-offset-2
                                                   transition-all duration-200 cursor-pointer"
                                            aria-label="{{ __('cart.update_quantity', ['name' => $item->service->name]) }}"
                                        >
                                            {{ __('cart.update') }}
                                        </button>

                                        {{-- Tooltip: availability hint --}}
                                        <div
                                            class="relative flex items-center"
                                            x-data="{ open: false }"
                                            @mouseenter="open = true"
                                            @mouseleave="open = false"
                                            @focusin="open = true"
                                            @focusout="open = false"
                                        >
                                            <button
                                                type="button"
                                                class="flex items-center justify-center w-5 h-5 rounded-full text-text-muted
                                                       hover:text-text-secondary
                                                       focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand/50 focus-visible:ring-offset-1
                                                       transition-colors duration-200 cursor-pointer"
                                                aria-label="{{ __('cart.availability_info') }}"
                                                :aria-expanded="open"
                                                :aria-describedby="open ? 'qty-hint-{{ $item->id }}' : undefined"
                                            >
                                                <x-heroicon-s-information-circle class="w-4 h-4 shrink-0" aria-hidden="true" />
                                            </button>

                                            <div
                                                id="qty-hint-{{ $item->id }}"
                                                role="tooltip"
                                                x-show="open"
                                                x-transition:enter="transition ease-out duration-150"
                                                x-transition:enter-start="opacity-0 -translate-y-1"
                                                x-transition:enter-end="opacity-100 translate-y-0"
                                                x-transition:leave="transition ease-in duration-100"
                                                x-transition:leave-start="opacity-100 translate-y-0"
                                                x-transition:leave-end="opacity-0 -translate-y-1"
                                                x-cloak
                                                class="absolute bottom-full left-1/2 -translate-x-1/2 mb-2 w-64 z-20
                                                       px-3 py-2 text-xs text-text-secondary bg-surface-raised
                                                       border border-border rounded-lg shadow-sm
                                                       pointer-events-none"
                                            >
                                                {{ __('cart.availability_hint') }}
                                                {{-- Arrow --}}
                                                <span
                                                    class="absolute top-full left-1/2 -translate-x-1/2 -mt-px
                                                           border-4 border-transparent border-t-border"
                                                    aria-hidden="true"
                                                ></span>
                                            </div>
                                        </div>
                                    </form>

                                    {{-- Remove form --}}
                                    <form
                                        action="{{ route('cart.remove', $item) }}"
                                        method="POST"
                                        aria-label="{{ __('cart.remove_from_cart', ['name' => $item->service->name]) }}"
                                    >
                                        @csrf
                                        @method('DELETE')
                                        <button
                                            type="submit"
                                            class="inline-flex items-center gap-1.5 h-9 px-3 text-sm font-medium rounded-lg
                                                   text-error hover:bg-error/5 hover:text-error
                                                   focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-error/50 focus-visible:ring-offset-2
                                                   transition-all duration-200 cursor-pointer"
                                            aria-label="{{ __('cart.remove_item', ['name' => $item->service->name]) }}"
                                        >
                                            <x-heroicon-m-trash class="h-4 w-4 shrink-0" aria-hidden="true" />
                                            {{ __('cart.remove') }}
                                        </button>
                                    </form>

                                </div>
                            </div>
                        </div>
                    </article>
                @endforeach

                </div>
            </div>

            {{-- ── Order summary sidebar ── --}}
            <aside aria-label="{{ __('cart.order_summary') }}">
                <x-ui.card class="sticky top-[calc(var(--header-offset)+1rem)]">
                    <h2 class="text-base font-semibold text-text-primary mb-4">
                        {{ __('cart.summary') }}
                    </h2>

                    <dl class="space-y-2 text-sm">
                        @foreach($cart->items as $item)
                            <div class="flex justify-between gap-3">
                                <dt class="text-text-secondary truncate min-w-0 flex-1">
                                    {{ $item->service->name }}
                                    @if($item->quantity > 1)
                                        <span class="text-text-muted"> ×&thinsp;{{ $item->quantity }}</span>
                                    @endif
                                </dt>
                                <dd class="shrink-0 font-medium text-text-primary tabular-nums">
                                    {{ number_format($item->total_price, 2, ',', ' ') }}&nbsp;{{ __('common.currency') }}
                                </dd>
                            </div>
                        @endforeach
                    </dl>

                    <div class="mt-4 pt-4 border-t border-border">
                        <div class="flex justify-between items-baseline gap-3">
                            <span class="text-sm font-medium text-text-secondary">{{ __('cart.total') }}</span>
                            <span class="text-xl font-bold text-text-primary tabular-nums">
                                {{ number_format($cart->items->sum('total_price'), 2, ',', ' ') }}&nbsp;{{ __('common.currency') }}
                            </span>
                        </div>
                        <p class="mt-1 text-xs text-text-muted">{{ __('cart.prices_gross', ['vat' => app(\App\Support\Settings\SettingsManager::class)->vatRate()]) }}</p>
                    </div>

                    {{-- Refundable deposit, paid at pickup: shown below the total, never added to it --}}
                    @if($depositTotal > 0)
                        <div class="mt-4 pt-4 border-t border-border">
                            <div class="flex justify-between items-baseline gap-3">
                                <span class="text-sm text-text-secondary">{{ __('checkout.refundable_deposit') }} <span class="text-text-muted">{{ __('checkout.at_pickup') }}</span></span>
                                <span class="text-sm font-semibold text-text-primary tabular-nums whitespace-nowrap">
                                    {{ number_format($depositTotal, 2, ',', ' ') }}&nbsp;{{ __('common.currency') }}
                                </span>
                            </div>
                        </div>
                    @endif

                    <div class="mt-6">
                        @if($closedBranch === null && $lineProblems === [])
                            <x-ui.button
                                href="{{ route('checkout.show') }}"
                                size="lg"
                                icon-right="arrow-right"
                                class="w-full justify-center"
                            >
                                {{ __('cart.checkout') }}
                            </x-ui.button>
                        @else
                            {{-- aria-disabled, not disabled: a keyboard user has to reach it to hear why it is closed --}}
                            <x-ui.button size="lg" class="w-full justify-center opacity-50 pointer-events-none" aria-disabled="true" aria-describedby="checkout-blocked">
                                {{ __('cart.checkout') }}
                            </x-ui.button>
                            <p id="checkout-blocked" class="mt-2 text-sm text-text-secondary text-center">{{ $closedBranch !== null ? __('cart.branch_closed.blocked') : __('cart.blocked') }}</p>
                        @endif
                    </div>

                    <div class="mt-3 text-center">
                        <a
                            href="{{ \App\Support\Terminology::forCurrentTenant()->catalogueUrl() }}"
                            class="text-sm text-text-muted hover:text-brand transition-colors duration-200
                                   focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand/50 rounded"
                        >
                            {{ __('cart.continue_shopping') }}
                        </a>
                    </div>
                </x-ui.card>
            </aside>

        </div>

    @else

        @if($closedBranch !== null)
            <div class="max-w-2xl mx-auto">
                @include('cart.partials.branch-closed')
            </div>
        @endif

        {{-- ── Empty state ── --}}
        <div class="max-w-md mx-auto text-center py-16">
            <div class="inline-flex items-center justify-center w-16 h-16 rounded-full bg-surface-sunken mb-6">
                <x-heroicon-o-shopping-cart class="h-8 w-8 text-text-muted" aria-hidden="true" />
            </div>
            <h2 class="text-xl font-semibold text-text-primary mb-2">
                {{ __('cart.empty_title') }}
            </h2>
            <p class="text-text-secondary mb-8">
                {{ \App\Support\Terminology::forCurrentTenant()->cartEmptyText() }}
            </p>
            <x-ui.button href="{{ \App\Support\Terminology::forCurrentTenant()->catalogueUrl() }}" icon="arrow-left">
                {{ \App\Support\Terminology::forCurrentTenant()->browseLabel() }}
            </x-ui.button>
        </div>

    @endif
</x-layout.section>

@endsection
