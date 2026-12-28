@extends('layouts.app')

@push('head')
    <meta property="og:title" content="{{ $service->meta_title ?? $service->name }}">
    <meta property="og:description" content="{{ $service->meta_description ?? $service->excerpt }}">
    <meta property="og:type" content="website">
    <meta property="og:url" content="{{ $service->publicUrl() }}">
    @if($service->featured_image)
        <meta property="og:image" content="{{ Storage::url($service->featured_image) }}">
    @endif
    <script type="application/ld+json">{!! $schemaService !!}</script>
    <script type="application/ld+json">{!! $schemaBreadcrumbs !!}</script>
    <style>[x-cloak] { display: none !important; }</style>
@endpush

@php
    $isRental = $service->service_type === \App\Enums\ServiceType::ItemRental;
    $bookingEnabled = app(\App\Support\Settings\SettingsManager::class)->isBookingEnabled();
    $rentalEnabled = app(\App\Support\Settings\SettingsManager::class)->isRentalEnabled();
    $contactPhone = app(\App\Support\Settings\SettingsManager::class)->contactInformation()['phone'] ?? null;
    $specs = $service->metadata['specs'] ?? [];
@endphp

@section('content')

{{-- Breadcrumbs --}}
<x-layout.container class="pt-6 pb-2">
    <nav class="text-sm text-text-muted" aria-label="Breadcrumb">
        <ol class="flex flex-wrap items-center gap-2">
            {{-- One trail for this list and the JSON-LD (ServiceBreadcrumbs); an unreachable
                 (inactive) category is shown as text, never as a link. --}}
            @foreach($breadcrumbs as $crumb)
                @if(! $loop->first)
                    <li><x-heroicon-m-chevron-right class="h-4 w-4" /></li>
                @endif
                @if($loop->last)
                    <li class="min-w-0 text-text-primary font-medium truncate" aria-current="page">{{ $crumb['name'] }}</li>
                @elseif($crumb['url'] !== null)
                    <li><a href="{{ $crumb['url'] }}" class="hover:text-text-primary transition-colors">{{ $crumb['name'] }}</a></li>
                @else
                    <li>{{ $crumb['name'] }}</li>
                @endif
            @endforeach
        </ol>
    </nav>
</x-layout.container>

@if($isRental)
    {{-- ═══════════════════════════════════════════════════════════
         RENTAL ITEM — Pattern B: Sticky Sidebar
         ═══════════════════════════════════════════════════════════ --}}
    <x-layout.section spacing="sm">
        {{-- Three parts, DOM order = phone order: intro, pricing, details (no `order-*`, so keyboard and screen reader
             follow the screen). From lg the pricing takes column 3 across both rows; `auto 1fr` keeps a tall sidebar
             from pushing the details down, and the row gap equals the old `space-y-8`. --}}
        <div class="grid grid-cols-1 lg:grid-cols-3 lg:grid-rows-[auto_1fr] gap-8 lg:gap-x-12 items-start">

            {{-- Image + title + badges + excerpt --}}
            <div class="lg:col-span-2 lg:col-start-1 lg:row-start-1 space-y-8">

                {{-- Image --}}
                @if($service->featured_image)
                    <x-media.image :src="$service->featured_image" :alt="$service->name" aspect="16/9" rounded="xl" />
                @else
                    <div class="aspect-[16/9] rounded-xl bg-surface-sunken flex items-center justify-center">
                        <x-heroicon-o-photo class="h-16 w-16 text-text-muted" />
                    </div>
                @endif

                {{-- Title + Badges --}}
                <div>
                    <h1 class="text-3xl md:text-4xl font-bold text-text-primary tracking-tight mb-3">
                        {{ $service->name }}
                    </h1>

                    <div class="flex flex-wrap items-center gap-2 mb-4 last:mb-0">
                        @if($service->brand)
                            <x-ui.badge variant="brand">{{ $service->brand }}</x-ui.badge>
                        @endif
                        @if($service->category)
                            <x-ui.badge variant="default">{{ $service->category->name }}</x-ui.badge>
                        @endif
                        {{-- Faza 5.4 (86cbahqgh) — was $service->quantity_total (tenant-wide
                             stock, ignoring both reservations and the selected branch).
                             $availableQuantity is the SAME number the tile the customer
                             clicked from shows (ServiceController::rentalAvailabilityFor(),
                             mirrors locationAvailabilityFor() used by the listings) — a
                             mismatch here is exactly the "two different numbers for the
                             same equipment" bug the ticket names. --}}
                        @if($availableQuantity !== null && $availableQuantity > 0)
                            <x-ui.badge variant="success" dot>{{ __('services.show.pcs_available', ['count' => $availableQuantity]) }}</x-ui.badge>
                        @elseif($availableQuantity !== null)
                            <x-ui.badge variant="error" dot>{{ __('services.show.unavailable') }}</x-ui.badge>
                        @endif
                    </div>

                    @if($service->excerpt ?? $service->description)
                        <p class="text-text-secondary leading-relaxed">
                            {{ $service->excerpt ?? $service->description }}
                        </p>
                    @endif
                </div>
            </div>

            {{-- Pricing + CTA + calendar; right-hand column from lg --}}
            <div class="lg:col-start-3 lg:row-start-1 lg:row-span-2">
                @php
                    $calendarId = 'cal-heading-' . $service->id;
                    $calApiUrl  = route('rental.calendar', $service);
                    $todayStr   = now()->toDateString();
                    $curYear    = (int) now()->year;
                    $curMonth   = (int) now()->month;

                    // Every amount this sidebar prints or hands to its script. All zero for "price on request":
                    // nothing about that product's price reaches the page. Only amounts above zero are shown.
                    $shownAmount = fn ($amount): float => $service->price_on_request ? 0.0 : (float) $amount;
                    $dayRate  = $shownAmount($service->price_per_day);
                    $longRate = $shownAmount($service->longDailyRate());
                    $hourRate = $shownAmount($service->price_per_hour);
                    $weekRate = $shownAmount($service->weeklyRate());
                    $deposit  = $shownAmount($service->deposit_amount);
                @endphp
                <div
                    class="sticky top-20"
                    x-data="availabilityCalendar({
                        apiUrl:       '{{ $calApiUrl }}',
                        today:        '{{ $todayStr }}',
                        currentYear:  {{ $curYear }},
                        currentMonth: {{ $curMonth }},
                        pricePerDay:  {{ $dayRate }},
                        pricePerDayLong: {{ $longRate }},
                        thresholdDays: {{ (int) ($service->price_threshold_days ?? 0) }},
                        pricePerWeek: {{ $weekRate }},
                        depositAmount: {{ $deposit }},
                        {{-- Faza 5.4 (86cbahqgh) — same selected branch as the badge
                             above; a full page reload (location.select's redirect
                             back to this same page) is what re-renders this literal,
                             so the calendar never needs to react to a change on its
                             own — see the report for what was verified about this. --}}
                        selectedLocationId: {{ $selectedLocationId !== null ? (int) $selectedLocationId : 'null' }},
                    })"
                    x-init="init()"
                >
                    <x-ui.card class="space-y-6">

                        {{-- Tiered Pricing Grid --}}
                        @if($dayRate > 0 || $longRate > 0 || $hourRate > 0 || $weekRate > 0)
                        <div>
                            <h2 class="text-sm font-semibold text-text-muted uppercase tracking-wider mb-3">{{ __('services.show.pricing') }}</h2>
                            <div class="grid grid-cols-2 gap-2">
                                {{-- Per day --}}
                                @if($dayRate > 0)
                                    <div class="rounded-lg bg-surface-sunken p-3 text-center">
                                        <div class="text-xl font-bold text-text-primary">{{ number_format($service->price_per_day, 0, ',', ' ') }} {{ __('common.currency') }}</div>
                                        <div class="text-xs text-text-muted mt-0.5">{{ __('services.show.per_day') }}</div>
                                        <div class="text-xs text-text-muted mt-0.5">({{ number_format(app(\App\Support\Settings\SettingsManager::class)->nettoPrice((float) $service->price_per_day), 2, ',', ' ') }} {{ __('common.currency') }} {{ __('services.show.net') }})</div>
                                    </div>
                                @endif

                                {{-- Per day long (tiered) --}}
                                @if($longRate > 0)
                                    <div class="rounded-lg bg-success/5 border border-success/20 p-3 text-center">
                                        <div class="text-xl font-bold text-success">{{ number_format($service->price_per_day_long, 0, ',', ' ') }} {{ __('common.currency') }}</div>
                                        <div class="text-xs text-success/70 mt-0.5">{{ __('services.show.from_days', ['days' => $service->price_threshold_days]) }}</div>
                                        <div class="text-xs text-success/60 mt-0.5">({{ number_format(app(\App\Support\Settings\SettingsManager::class)->nettoPrice((float) $service->price_per_day_long), 2, ',', ' ') }} {{ __('common.currency') }} {{ __('services.show.net') }})</div>
                                    </div>
                                @endif

                                {{-- Per hour --}}
                                @if($hourRate > 0)
                                    <div class="rounded-lg bg-surface-sunken p-3 text-center">
                                        <div class="text-lg font-bold text-text-primary">{{ number_format($service->price_per_hour, 0, ',', ' ') }} {{ __('common.currency') }}</div>
                                        <div class="text-xs text-text-muted mt-0.5">{{ __('services.show.per_hour') }}</div>
                                        <div class="text-xs text-text-muted mt-0.5">({{ number_format(app(\App\Support\Settings\SettingsManager::class)->nettoPrice((float) $service->price_per_hour), 2, ',', ' ') }} {{ __('common.currency') }} {{ __('services.show.net') }})</div>
                                    </div>
                                @endif

                                {{-- Per week --}}
                                @if($weekRate > 0)
                                    <div class="rounded-lg bg-surface-sunken p-3 text-center">
                                        <div class="text-lg font-bold text-text-primary">{{ number_format($service->price_per_week, 0, ',', ' ') }} {{ __('common.currency') }}</div>
                                        <div class="text-xs text-text-muted mt-0.5">{{ __('services.show.per_week') }}</div>
                                        <div class="text-xs text-text-muted mt-0.5">({{ number_format(app(\App\Support\Settings\SettingsManager::class)->nettoPrice((float) $service->price_per_week), 2, ',', ' ') }} {{ __('common.currency') }} {{ __('services.show.net') }})</div>
                                    </div>
                                @endif
                            </div>
                        </div>
                        @endif

                        {{-- Deposit --}}
                        @if($deposit > 0)
                            <div class="flex items-center justify-between py-3 border-t border-border">
                                <span class="text-sm text-text-secondary">{{ __('services.show.deposit') }}</span>
                                <span class="text-sm font-semibold text-text-primary">{{ number_format($service->deposit_amount, 0, ',', ' ') }} {{ __('common.currency') }}</span>
                            </div>
                        @endif

                        {{-- Price breakdown (when dates selected) --}}
                        @if($dayRate > 0)
                        <div x-show="rentalDays > 0" x-transition class="rounded-lg bg-surface-sunken p-4 space-y-1.5 text-sm">
                            <div class="flex justify-between">
                                <span class="text-text-secondary">
                                    <span x-text="rentalDays"></span> <span x-text="rentalDays === 1 ? @js(__('services.show.day')) : @js(__('services.show.days'))"></span>
                                    &times; <span x-text="formatPrice(unitPrice)"></span> {{ __('common.currency') }}
                                </span>
                                <span class="font-medium text-text-primary" x-text="formatPrice(totalPrice) + ' ' + @js(__('common.currency'))"></span>
                            </div>
                            <template x-if="isDiscounted">
                                <div class="text-xs text-success">{{ __('services.show.long_discount') }}</div>
                            </template>
                            @if($deposit > 0)
                            <div class="flex justify-between text-text-secondary">
                                <span>{{ __('services.show.deposit') }}</span>
                                <span>+ {{ number_format($service->deposit_amount, 2, ',', ' ') }} {{ __('common.currency') }}</span>
                            </div>
                            @endif
                        </div>
                        @endif

                        {{-- CTA --}}
                        @if($service->price_on_request)
                        {{-- Price-on-request: inquiry CTA instead of cart --}}
                        <div class="space-y-3">
                            <p class="text-sm text-text-muted text-center">{{ __('services.show.price_individual') }}</p>
                            <button
                                type="button"
                                x-data
                                @click="$dispatch('open-inquiry-modal')"
                                class="inline-flex items-center justify-center font-medium rounded-xl transition-all duration-200 text-base px-6 py-3 gap-2 w-full min-h-11 bg-brand text-white hover:bg-brand-hover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand focus-visible:ring-offset-2 cursor-pointer"
                                aria-haspopup="dialog"
                            >
                                {{ __('services.show.ask_price') }}
                            </button>
                            @if($contactPhone)
                                <x-ui.button variant="secondary" href="tel:{{ $contactPhone }}" size="lg" icon="phone" class="w-full">
                                    {{ __('services.show.or_call', ['phone' => $contactPhone]) }}
                                </x-ui.button>
                            @endif
                        </div>
                        @elseif($rentalEnabled)
                        <div class="space-y-3">
                            @if($service->isOrderableOnline())
                                @auth
                                    <form method="POST" action="{{ route('cart.add') }}" x-show="canBook" x-transition>
                                        @csrf
                                        <input type="hidden" name="service_id" value="{{ $service->id }}">
                                        <input type="hidden" name="start_date" :value="selectedStart">
                                        <input type="hidden" name="end_date" :value="selectedEnd">
                                        <input type="hidden" name="quantity" value="1">
                                        <button
                                            type="submit"
                                            class="inline-flex items-center justify-center font-medium rounded-xl transition-all duration-200 text-base px-6 py-3 gap-2 w-full min-h-11 bg-brand text-white hover:bg-brand-hover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed cursor-pointer"
                                            :disabled="!canBook"
                                            :aria-disabled="!canBook"
                                        >
                                            <svg class="w-5 h-5 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="1.5" stroke="currentColor" aria-hidden="true">
                                                <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 3h1.386c.51 0 .955.343 1.087.835l.383 1.437M7.5 14.25a3 3 0 0 0-3 3h15.75m-12.75-3h11.218c1.121-2.3 2.1-4.684 2.924-7.138a60.114 60.114 0 0 0-16.536-1.84M7.5 14.25 5.106 5.272M6 20.25a.75.75 0 1 1-1.5 0 .75.75 0 0 1 1.5 0Zm12.75 0a.75.75 0 1 1-1.5 0 .75.75 0 0 1 1.5 0Z" />
                                            </svg>
                                            {{ __('services.show.add_to_cart') }}
                                        </button>
                                    </form>
                                    <p x-show="!canBook" class="text-xs text-text-muted text-center">{{ __('services.show.pick_dates') }}</p>
                                @else
                                    <a
                                        href="{{ route('login') }}"
                                        class="inline-flex items-center justify-center font-medium rounded-xl transition-all duration-200 text-base px-6 py-3 gap-2 w-full min-h-11 bg-brand text-white hover:bg-brand-hover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand focus-visible:ring-offset-2 cursor-pointer"
                                    >
                                        {{ __('services.show.login_to_book') }}
                                    </a>
                                @endauth
                            @else
                                <p class="text-sm text-text-secondary text-center">{{ __('Tego produktu nie można teraz zamówić przez stronę. Skontaktuj się z wypożyczalnią.') }}</p>
                            @endif
                            @if($contactPhone)
                                <x-ui.button variant="secondary" href="tel:{{ $contactPhone }}" size="lg" icon="phone" class="w-full">
                                    {{ __('services.show.or_call', ['phone' => $contactPhone]) }}
                                </x-ui.button>
                            @endif
                        </div>
                        @endif

                        {{-- Availability badge — same $availableQuantity as the badge
                             above and the tile this page was reached from (Faza 5.4,
                             86cbahqgh); was $service->quantity_total. --}}
                        @if($availableQuantity !== null && $availableQuantity > 0)
                            <div class="flex items-center gap-2 text-sm text-success pt-2 border-t border-border">
                                <span class="h-2 w-2 rounded-full bg-success"></span>
                                {{ __('services.show.available_qty', ['count' => $availableQuantity]) }}
                            </div>
                        @elseif($availableQuantity !== null)
                            <div class="flex items-center gap-2 text-sm text-error pt-2 border-t border-border">
                                <span class="h-2 w-2 rounded-full bg-error"></span>
                                {{ __('services.show.unavailable') }}
                            </div>
                        @endif

                        {{-- "Dostępne też w" — Faza 5.5 (86cbahqgn). Only ever
                             non-empty when a branch is selected AND at least one
                             OTHER active branch has stock (ServiceController::
                             availableElsewhere()'s own docblock has the full
                             decision + why). Each row re-submits the same
                             location.select form header.blade.php's switcher
                             uses, with redirect_to = THIS product page, so the
                             customer lands back here already on the new branch. --}}
                        @if(!empty($availableElsewhere))
                            <div class="pt-2 border-t border-border" role="region" aria-label="{{ __('services.show.other_branches_label') }}">
                                <h2 class="text-sm font-semibold text-text-muted uppercase tracking-wider mb-2">{{ __('services.show.available_also_in') }}</h2>
                                <ul class="space-y-1">
                                    @foreach($availableElsewhere as $row)
                                        <li>
                                            <form method="POST" action="{{ route('location.select') }}">
                                                @csrf
                                                <input type="hidden" name="location_id" value="{{ $row['location']->id }}">
                                                <input type="hidden" name="redirect_to" value="{{ url()->full() }}">
                                                <button
                                                    type="submit"
                                                    class="flex w-full min-h-11 items-center justify-between gap-2 px-2 py-1.5 rounded-lg text-sm text-left text-text-secondary
                                                           hover:text-text-primary hover:bg-surface-sunken transition-colors duration-150 ease-out cursor-pointer
                                                           focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand focus-visible:ring-offset-1"
                                                    aria-label="{{ __('services.show.switch_branch', ['name' => $row['location']->name, 'count' => $row['quantity']]) }}"
                                                >
                                                    <span class="flex items-center gap-1.5 min-w-0">
                                                        <x-heroicon-m-map-pin class="h-4 w-4 shrink-0 text-text-muted" aria-hidden="true" />
                                                        <span class="truncate">{{ $row['location']->name }}</span>
                                                    </span>
                                                    <span class="text-text-primary font-medium shrink-0">{{ $row['quantity'] }} {{ __('common.pcs') }}</span>
                                                </button>
                                            </form>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endif
                        {{-- ─── Availability Calendar (inside same card) ─── --}}
                        @if(!$service->price_on_request)
                        <div
                            class="border-t border-border pt-5 -mx-6 px-6"
                            role="region"
                            aria-label="{{ __('services.show.calendar_label') }}"
                        >
                        {{-- Header: month nav --}}
                        <div class="flex items-center justify-between pb-3">
                            <div role="group" aria-label="{{ __('services.show.calendar_nav') }}" class="flex items-center gap-1">
                                <button
                                    @click="prevMonth()"
                                    :disabled="isPrevDisabled"
                                    :aria-disabled="isPrevDisabled"
                                    aria-label="{{ __('services.show.prev_month') }}"
                                    class="flex items-center justify-center w-9 h-9 rounded-lg text-text-muted
                                           hover:text-text-primary hover:bg-surface-sunken
                                           disabled:opacity-30 disabled:cursor-not-allowed
                                           transition-colors duration-150 ease-out
                                           focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand focus-visible:ring-offset-1"
                                >
                                    <svg class="w-4 h-4" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 12L6 8l4-4"/></svg>
                                </button>

                                <h2
                                    :id="'{{ $calendarId }}'"
                                    x-text="headingLabel"
                                    aria-live="polite"
                                    aria-atomic="true"
                                    class="w-36 text-center text-sm font-semibold text-text-primary select-none"
                                ></h2>

                                <button
                                    @click="nextMonth()"
                                    aria-label="{{ __('services.show.next_month') }}"
                                    class="flex items-center justify-center w-9 h-9 rounded-lg text-text-muted
                                           hover:text-text-primary hover:bg-surface-sunken
                                           transition-colors duration-150 ease-out
                                           focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand focus-visible:ring-offset-1"
                                >
                                    <svg class="w-4 h-4" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 4l4 4-4 4"/></svg>
                                </button>
                            </div>
                        </div>

                        <div class="px-4 pb-4">

                            {{-- Day-of-week headers (Mon–Sun, Polish, Monday-first) --}}
                            <div class="grid grid-cols-7 mb-1" role="row" aria-hidden="true">
                                <div class="flex items-center justify-center h-7">
                                    <abbr title="{{ __('services.show.weekday.mon') }}" class="text-xs uppercase tracking-wide text-text-muted no-underline">{{ __('services.show.weekday_short.mon') }}</abbr>
                                </div>
                                <div class="flex items-center justify-center h-7">
                                    <abbr title="{{ __('services.show.weekday.tue') }}" class="text-xs uppercase tracking-wide text-text-muted no-underline">{{ __('services.show.weekday_short.tue') }}</abbr>
                                </div>
                                <div class="flex items-center justify-center h-7">
                                    <abbr title="{{ __('services.show.weekday.wed') }}" class="text-xs uppercase tracking-wide text-text-muted no-underline">{{ __('services.show.weekday_short.wed') }}</abbr>
                                </div>
                                <div class="flex items-center justify-center h-7">
                                    <abbr title="{{ __('services.show.weekday.thu') }}" class="text-xs uppercase tracking-wide text-text-muted no-underline">{{ __('services.show.weekday_short.thu') }}</abbr>
                                </div>
                                <div class="flex items-center justify-center h-7">
                                    <abbr title="{{ __('services.show.weekday.fri') }}" class="text-xs uppercase tracking-wide text-text-muted no-underline">{{ __('services.show.weekday_short.fri') }}</abbr>
                                </div>
                                <div class="flex items-center justify-center h-7">
                                    <abbr title="{{ __('services.show.weekday.sat') }}" class="text-xs uppercase tracking-wide text-text-muted no-underline">{{ __('services.show.weekday_short.sat') }}</abbr>
                                </div>
                                <div class="flex items-center justify-center h-7">
                                    <abbr title="{{ __('services.show.weekday.sun') }}" class="text-xs uppercase tracking-wide text-text-muted no-underline">{{ __('services.show.weekday_short.sun') }}</abbr>
                                </div>
                            </div>

                            {{-- Calendar grid — skeleton while loading --}}
                            <div
                                x-show="loading"
                                role="status"
                                :aria-busy="loading"
                                aria-label="{{ __('services.show.calendar_loading') }}"
                                class="grid grid-cols-7 gap-1"
                            >
                                <template x-for="n in 42" :key="n">
                                    <div class="aspect-square rounded-lg bg-surface-sunken animate-pulse"></div>
                                </template>
                            </div>

                            {{-- Calendar grid — populated cells --}}
                            <div
                                x-show="!loading"
                                x-transition:enter="transition ease-out duration-200"
                                x-transition:enter-start="opacity-0"
                                x-transition:enter-end="opacity-100"
                                role="grid"
                                :aria-labelledby="'{{ $calendarId }}'"
                                class="grid grid-cols-7 gap-1"
                            >
                                <template x-for="(cell, idx) in dayCells" :key="idx">
                                    <div
                                        :role="cell.day ? 'gridcell' : 'presentation'"
                                        :aria-label="cell.ariaLabel"
                                        :aria-disabled="cell.ariaDisabled"
                                        :aria-current="cell.ariaCurrent"
                                        @click="cell.clickable && selectDate(cell.dateStr)"
                                        :class="selectionClass(cell.dateStr) ? [selectionClass(cell.dateStr)] : [cell.classes, 'rounded-lg']"
                                        class="relative aspect-square flex items-center justify-center text-sm font-medium select-none transition-all duration-150"
                                    >
                                        <span x-text="cell.day" :class="cell.dayClasses"></span>

                                        {{-- Partial: remaining units badge --}}
                                        <template x-if="cell.showBadge">
                                            <span
                                                x-text="cell.availableQty"
                                                class="absolute bottom-0.5 right-0.5 text-[9px] font-bold leading-none text-warning"
                                                aria-hidden="true"
                                            ></span>
                                        </template>
                                    </div>
                                </template>
                            </div>

                            {{-- Legend --}}
                            <div class="flex items-center justify-center gap-4 mt-4 pt-3 border-t border-border">
                                <span class="flex items-center gap-1.5 text-xs text-text-muted">
                                    <span class="w-3 h-3 rounded-full bg-success/60 shrink-0" aria-hidden="true"></span>
                                    {{ __('services.show.legend_available') }}
                                </span>
                                <span class="flex items-center gap-1.5 text-xs text-text-muted">
                                    <span class="w-3 h-3 rounded-full bg-warning/60 shrink-0" aria-hidden="true"></span>
                                    {{ __('services.show.legend_limited') }}
                                </span>
                                <span class="flex items-center gap-1.5 text-xs text-text-muted">
                                    <span class="w-3 h-3 rounded-full bg-border-strong shrink-0" aria-hidden="true"></span>
                                    {{ __('services.show.legend_unavailable') }}
                                </span>
                            </div>
                        </div>
                        {{-- Availability result for selected range --}}
                        <div x-show="selectedStart && selectedEnd && !rangeChecking && rangeAvailableQty !== null" x-transition class="mt-4 text-sm" aria-live="polite">
                            <p x-show="rangeAvailableQty > 0" class="text-success flex items-center gap-1.5">
                                <span class="h-2 w-2 rounded-full bg-success shrink-0"></span>
                                {!! __('services.show.range_available', ['count' => '<span x-text="rangeAvailableQty"></span>']) !!}
                            </p>
                            <p x-show="rangeAvailableQty === 0" class="text-error flex items-center gap-1.5">
                                <span class="h-2 w-2 rounded-full bg-error shrink-0"></span>
                                {{ __('services.show.range_unavailable') }}
                            </p>
                        </div>
                        <div x-show="rangeChecking" class="mt-4 text-sm text-text-muted">{{ __('services.show.checking') }}</div>
                        </div>
                        @endif {{-- !price_on_request --}}
                        {{-- ─── /Availability Calendar ─── --}}
                    </x-ui.card>

                    {{-- ─── Inquiry Modal (price_on_request) — must stay inside x-data scope for x-teleport to work ─── --}}
                    @if($service->price_on_request)
                    @php
                        $inquiryPrivacyPath = app(\App\Support\Cms\LegalLinks::class)->privacyPath(request()->attributes->get('tenant'));
                    @endphp
                    <template x-teleport="body">
        <div
            x-data="{
                open: false,
                name: '',
                email: '',
                phone: '',
                message: '',
                date_from: '',
                date_to: '',
                contact_confirm_url: '',
                form_token: @js(app(\App\Support\Inquiries\InquiryFormGuard::class)->token()),
                loading: false,
                success: false,
                error: '',
                errors: {},
                reset() {
                    this.name = '';
                    this.email = '';
                    this.phone = '';
                    this.message = '';
                    this.date_from = '';
                    this.date_to = '';
                    this.contact_confirm_url = '';
                    this.loading = false;
                    this.success = false;
                    this.error = '';
                    this.errors = {};
                },
                showErrors(errors) {
                    this.errors = Object.fromEntries(Object.entries(errors).map(([field, messages]) => [field, messages[0]]));
                    this.error = this.errors.form_token ?? @js(__('services.inquiry.check_fields'));
                    const first = Object.keys(this.errors).find(field => document.getElementById('inquiry-' + field));
                    if (first) {
                        this.$nextTick(() => document.getElementById('inquiry-' + first).focus());
                    }
                },
                submit() {
                    this.loading = true;
                    this.error = '';
                    this.errors = {};
                    fetch('{{ route('service.inquiry', $service) }}', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content
                        },
                        body: JSON.stringify({
                            name: this.name,
                            email: this.email,
                            phone: this.phone,
                            message: this.message,
                            date_from: this.date_from,
                            date_to: this.date_to,
                            contact_confirm_url: this.contact_confirm_url,
                            form_token: this.form_token
                        })
                    })
                    .then(async r => {
                        const d = await r.json().catch(() => ({}));
                        if (r.ok && d.success) {
                            this.success = true;
                        } else if (r.status === 422 && d.errors) {
                            this.showErrors(d.errors);
                        } else if (r.status === 429 && d.message) {
                            this.error = d.message;
                        } else if (r.status === 419) {
                            this.error = @js(__('services.inquiry.reload'));
                        } else {
                            this.error = @js(__('services.show.error_generic'));
                        }
                    })
                    .catch(() => {
                        this.error = @js(__('services.inquiry.network_error'));
                    })
                    .finally(() => {
                        this.loading = false;
                    });
                }
            }"
            x-on:open-inquiry-modal.window="open = true; reset()"
            x-on:keydown.escape.window="open = false"
            x-show="open"
            x-cloak
            role="dialog"
            aria-modal="true"
            aria-label="{{ __('services.show.ask_price') }}"
            class="fixed inset-0 z-[var(--z-modal)] flex items-center justify-center px-4"
            x-transition:enter="transition ease-out duration-200"
            x-transition:enter-start="opacity-0"
            x-transition:enter-end="opacity-100"
            x-transition:leave="transition ease-in duration-150"
            x-transition:leave-start="opacity-100"
            x-transition:leave-end="opacity-0"
        >
            {{-- Backdrop --}}
            <div
                class="absolute inset-0 bg-surface-overlay"
                @click="open = false"
                aria-hidden="true"
            ></div>

            {{-- Panel --}}
            <div
                class="relative w-full max-w-md max-h-[90vh] overflow-y-auto rounded-2xl bg-surface-raised shadow-xl"
                x-transition:enter="transition ease-out duration-200"
                x-transition:enter-start="opacity-0 scale-95"
                x-transition:enter-end="opacity-100 scale-100"
                x-transition:leave="transition ease-in duration-150"
                x-transition:leave-start="opacity-100 scale-100"
                x-transition:leave-end="opacity-0 scale-95"
                x-trap.inert.noscroll="open"
            >
                {{-- Header --}}
                <div class="flex items-center justify-between border-b border-border px-6 py-4">
                    <h2 class="text-base font-semibold text-text-primary" id="inquiry-modal-title">
                        {{ __('services.show.ask_price') }}
                    </h2>
                    <button
                        @click="open = false"
                        type="button"
                        class="flex items-center justify-center min-h-9 min-w-9 rounded-lg text-text-muted hover:text-text-primary hover:bg-surface-sunken transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
                        aria-label="{{ __('services.show.close_dialog') }}"
                    >
                        <x-heroicon-m-x-mark class="h-5 w-5" />
                    </button>
                </div>

                <div class="px-6 py-5">
                    {{-- Service name context --}}
                    <p class="text-sm text-text-muted mb-5">
                        {!! __('services.show.inquiry_about', ['name' => '<span class="font-medium text-text-secondary">'.e($service->name).'</span>']) !!}
                    </p>

                    {{-- Success state --}}
                    <div
                        x-show="success"
                        x-transition
                        class="rounded-xl bg-success/5 border border-success/20 p-4 text-sm text-success"
                        role="status"
                        aria-live="polite"
                    >
                        {{ __('services.show.inquiry_thanks') }}
                    </div>

                    {{-- Form --}}
                    <form
                        x-show="!success"
                        @submit.prevent="submit()"
                        novalidate
                        class="space-y-4"
                        aria-labelledby="inquiry-modal-title"
                    >
                        <div>
                            <label for="inquiry-name" class="mb-1.5 block text-sm font-medium text-text-primary">
                                {{ __('services.show.full_name') }} <span class="text-error" aria-hidden="true">*</span>
                            </label>
                            <input
                                id="inquiry-name"
                                :aria-invalid="errors.name ? 'true' : 'false'"
                                aria-describedby="inquiry-name-error"
                                type="text"
                                x-model="name"
                                required
                                aria-required="true"
                                maxlength="100"
                                autocomplete="name"
                                class="w-full min-h-11 rounded-xl border border-border bg-surface px-3.5 py-2.5 text-sm text-text-primary placeholder:text-text-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand focus-visible:ring-offset-2 transition-shadow"
                                placeholder="{{ __('services.show.full_name_placeholder') }}"
                            >
                            <p id="inquiry-name-error" x-show="errors.name" x-text="errors.name" x-cloak class="mt-1 text-sm text-error"></p>
                        </div>

                        <div>
                            <label for="inquiry-email" class="mb-1.5 block text-sm font-medium text-text-primary">
                                {{ __('services.show.email') }} <span class="text-error" aria-hidden="true">*</span>
                            </label>
                            <input
                                id="inquiry-email"
                                :aria-invalid="errors.email ? 'true' : 'false'"
                                aria-describedby="inquiry-email-error"
                                type="email"
                                x-model="email"
                                required
                                aria-required="true"
                                maxlength="255"
                                autocomplete="email"
                                class="w-full min-h-11 rounded-xl border border-border bg-surface px-3.5 py-2.5 text-sm text-text-primary placeholder:text-text-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand focus-visible:ring-offset-2 transition-shadow"
                                placeholder="{{ __('services.show.email_placeholder') }}"
                            >
                            <p id="inquiry-email-error" x-show="errors.email" x-text="errors.email" x-cloak class="mt-1 text-sm text-error"></p>
                        </div>

                        <div>
                            <label for="inquiry-phone" class="mb-1.5 block text-sm font-medium text-text-primary">
                                {{ __('services.show.phone') }}
                            </label>
                            <input
                                id="inquiry-phone"
                                :aria-invalid="errors.phone ? 'true' : 'false'"
                                aria-describedby="inquiry-phone-error"
                                type="tel"
                                x-model="phone"
                                maxlength="20"
                                autocomplete="tel"
                                class="w-full min-h-11 rounded-xl border border-border bg-surface px-3.5 py-2.5 text-sm text-text-primary placeholder:text-text-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand focus-visible:ring-offset-2 transition-shadow"
                                placeholder="+48 600 000 000"
                            >
                            <p id="inquiry-phone-error" x-show="errors.phone" x-text="errors.phone" x-cloak class="mt-1 text-sm text-error"></p>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div>
                                <label for="inquiry-date_from" class="mb-1.5 block text-sm font-medium text-text-primary">
                                    {{ __('services.inquiry.date_from') }}
                                </label>
                                <input
                                    id="inquiry-date_from"
                                    :aria-invalid="errors.date_from ? 'true' : 'false'"
                                    aria-describedby="inquiry-date_from-error"
                                    type="date"
                                    x-model="date_from"
                                    min="{{ today()->toDateString() }}"
                                    class="w-full min-h-11 rounded-xl border border-border bg-surface px-3.5 py-2.5 text-sm text-text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand focus-visible:ring-offset-2 transition-shadow"
                                >
                                <p id="inquiry-date_from-error" x-show="errors.date_from" x-text="errors.date_from" x-cloak class="mt-1 text-sm text-error"></p>
                            </div>
                            <div>
                                <label for="inquiry-date_to" class="mb-1.5 block text-sm font-medium text-text-primary">
                                    {{ __('services.inquiry.date_to') }}
                                </label>
                                <input
                                    id="inquiry-date_to"
                                    :aria-invalid="errors.date_to ? 'true' : 'false'"
                                    aria-describedby="inquiry-date_to-error"
                                    type="date"
                                    x-model="date_to"
                                    min="{{ today()->toDateString() }}"
                                    class="w-full min-h-11 rounded-xl border border-border bg-surface px-3.5 py-2.5 text-sm text-text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand focus-visible:ring-offset-2 transition-shadow"
                                >
                                <p id="inquiry-date_to-error" x-show="errors.date_to" x-text="errors.date_to" x-cloak class="mt-1 text-sm text-error"></p>
                            </div>
                        </div>

                        <div>
                            <label for="inquiry-message" class="mb-1.5 block text-sm font-medium text-text-primary">
                                {{ __('services.show.message') }}
                            </label>
                            <textarea
                                id="inquiry-message"
                                :aria-invalid="errors.message ? 'true' : 'false'"
                                aria-describedby="inquiry-message-error"
                                x-model="message"
                                rows="3"
                                maxlength="1000"
                                class="w-full rounded-xl border border-border bg-surface px-3.5 py-2.5 text-sm text-text-primary placeholder:text-text-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand focus-visible:ring-offset-2 transition-shadow resize-none"
                                placeholder="{{ __('services.show.message_placeholder') }}"
                            ></textarea>
                            <p id="inquiry-message-error" x-show="errors.message" x-text="errors.message" x-cloak class="mt-1 text-sm text-error"></p>
                        </div>

                        {{-- Honeypot: people never see or reach it --}}
                        <div class="sr-only" aria-hidden="true">
                            <label for="inquiry-confirm">{{ __('services.inquiry.leave_empty') }}</label>
                            <input id="inquiry-confirm" type="text" x-model="contact_confirm_url" tabindex="-1" autocomplete="off">
                        </div>

                        <p class="text-xs text-text-muted">
                            {{ __('services.inquiry.privacy_notice') }}
                            @if($inquiryPrivacyPath)
                                <a href="{{ $inquiryPrivacyPath }}" target="_blank" rel="noopener" class="underline text-text-secondary hover:text-brand">{{ __('services.inquiry.privacy_link') }}</a>
                            @endif
                        </p>

                        {{-- Error message --}}
                        <div
                            x-show="error"
                            x-text="error"
                            role="alert"
                            aria-live="assertive"
                            class="text-sm text-error"
                        ></div>

                        <button
                            type="submit"
                            :disabled="loading"
                            :aria-busy="loading"
                            class="inline-flex items-center justify-center font-medium rounded-xl transition-all duration-200 text-base px-6 py-3 gap-2 w-full min-h-11 bg-brand text-white hover:bg-brand-hover focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed cursor-pointer"
                        >
                            <span x-show="!loading">{{ __('services.show.send_inquiry') }}</span>
                            <span x-show="loading" x-cloak class="flex items-center gap-2" aria-hidden="true">
                                <svg class="animate-spin h-4 w-4" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                </svg>
                                {{ __('services.show.sending') }}
                            </span>
                        </button>
                    </form>
                </div>
            </div>
        </div>
                    </template>
                    @endif
                    {{-- ─── /Inquiry Modal ─── --}}

                </div>
            </div>

            {{-- Body, specs, blocks, related. Hidden when there is none of them: an empty box would still add a gap.
                 A grid item does not collapse margins with the row gap, so a body opening with a heading loses its top
                 margin here (`!`: prose-typography.css is unlayered and would win). --}}
            <div class="lg:col-span-2 lg:col-start-1 lg:row-start-2 space-y-8 not-has-[*]:hidden [&>div:first-child>:first-child]:mt-0!">
                {{-- Body Content (prose) --}}
                {{-- Kept even though NormalizesEmptyJsonToNull now stops NEW empty saves at the
                     source (app/Traits/NormalizesEmptyJsonToNull.php): rows already holding
                     `<p></p>` from before that trait existed are only cleaned up by the
                     one-time migration (2026_08_30_150000), not retroactively by this view. --}}
                @if($service->body && trim(strip_tags($service->body)))
                    <div class="prose prose-lg prose-registro max-w-none">
                        {!! clean($service->body) !!}
                    </div>
                @endif

                {{-- Technical Specifications --}}
                @php
                    // Filter out empty repeater entries (null label/value)
                    $filteredSpecs = collect($specs)->filter(function ($spec, $index) {
                        if (is_array($spec)) {
                            return !empty($spec['label']) || !empty($spec['value']);
                        }
                        return !empty($spec); // legacy format
                    })->all();
                @endphp
                @if(!empty($filteredSpecs))
                    <div>
                        <h2 class="text-lg font-semibold text-text-primary mb-4">{{ __('services.show.specs') }}</h2>
                        <div class="rounded-xl border border-border overflow-hidden">
                            @foreach($filteredSpecs as $index => $spec)
                                @php
                                    // Support both new format [{label, value, unit}] and legacy {key: value}
                                    $isNewFormat = is_array($spec) && isset($spec['label']);
                                    $label = $isNewFormat ? (string) ($spec['label'] ?? '') : ucfirst(str_replace('_', ' ', $index));
                                    $value = $isNewFormat ? (string) ($spec['value'] ?? '') : (string) $spec;
                                    $unit = $isNewFormat ? (string) ($spec['unit'] ?? '') : '';
                                @endphp
                                <div @class([
                                    'flex items-center justify-between px-4 py-3 text-sm',
                                    'bg-surface-sunken' => $loop->even,
                                    'bg-surface-raised' => $loop->odd,
                                ])>
                                    <span class="text-text-secondary font-medium">{{ $label }}</span>
                                    <span class="text-text-primary font-semibold">{{ $value }}{{ $unit ? " {$unit}" : '' }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif

                {{-- Builder Blocks --}}
                @if($service->content)
                    @foreach($service->content as $block)
                        @php $blockType = $block['type'] ?? ''; @endphp

                        @if($blockType === 'text_block')
                            <x-content-blocks.text-block :data="$block['data']" />
                        @elseif($blockType === 'content_grid')
                            <x-content-blocks.content-grid :data="$block['data']" />
                        @elseif($blockType === 'image' && !empty($block['data']['image']))
                            <div>
                                <x-media.image :src="$block['data']['image']" :alt="$block['data']['alt'] ?? ''" rounded="xl" />
                                @if(!empty($block['data']['caption']))
                                    <p class="text-sm text-text-muted text-center mt-3">{{ $block['data']['caption'] }}</p>
                                @endif
                            </div>
                        @endif
                    @endforeach
                @endif

                {{-- Related Products --}}
                @if($relatedServices->count() > 0)
                    <div>
                        <h2 class="text-lg font-semibold text-text-primary mb-4">{{ __('services.show.related_products') }}</h2>
                        <x-layout.grid cols="2" gap="4">
                            @foreach($relatedServices as $related)
                                <x-ui.card hover href="{{ $related->publicUrl() }}" class="group">
                                    @if($related->featured_image)
                                        <div class="-mx-6 -mt-6 mb-4 overflow-hidden rounded-t-xl">
                                            <x-media.image :src="$related->featured_image" :alt="$related->name" aspect="16/9" rounded="none" />
                                        </div>
                                    @endif
                                    <h3 class="font-semibold text-text-primary group-hover:text-brand transition-colors text-sm">{{ $related->name }}</h3>
                                    @if($related->price_on_request)
                                        <p class="text-sm text-text-muted mt-1">{{ __('storefront.card.on_request') }}</p>
                                    @elseif((float) $related->price_per_day > 0)
                                        <p class="text-sm text-text-muted mt-1">{{ __('services.show.from_per_day', ['price' => number_format($related->price_per_day, 0, ',', ' ')]) }}</p>
                                    @endif
                                </x-ui.card>
                            @endforeach
                        </x-layout.grid>
                    </div>
                @endif
            </div>
        </div>
    </x-layout.section>

@else
    {{-- ═══════════════════════════════════════════════════════════
         TIME_SLOT SERVICE — Standard 2-column layout
         ═══════════════════════════════════════════════════════════ --}}
    <x-layout.section spacing="sm">
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-12 items-start">

            {{-- Left: Image --}}
            <div>
                @if($service->featured_image)
                    <x-media.image :src="$service->featured_image" :alt="$service->name" aspect="4/3" rounded="xl" />
                @else
                    <div class="aspect-[4/3] rounded-xl bg-surface-sunken flex items-center justify-center">
                        <x-heroicon-o-photo class="h-16 w-16 text-text-muted" />
                    </div>
                @endif
            </div>

            {{-- Right: Info + CTA --}}
            <div>
                <h1 class="text-3xl md:text-4xl font-bold text-text-primary tracking-tight mb-4">
                    {{ $service->name }}
                </h1>

                @if($service->excerpt)
                    <p class="text-lg text-text-secondary mb-6">{{ $service->excerpt }}</p>
                @endif

                @if($service->duration_minutes)
                    <div class="mb-4">
                        <x-ui.badge variant="default" icon="clock">{{ $service->formatted_duration }}</x-ui.badge>
                    </div>
                @endif

                @if($service->price)
                    <div class="text-3xl font-bold text-text-primary mb-8">
                        {{ $service->price_from ? __('common.from').' ' : '' }}{{ number_format($service->price_from ?? $service->price, 0, ',', ' ') }} {{ __('common.currency') }}
                    </div>
                @endif

                @auth
                    @if($bookingEnabled)
                        <x-ui.button href="{{ route('booking.step', ['step' => 1]) }}" size="lg" icon-right="arrow-right" class="w-full sm:w-auto">
                            {{ __('services.show.book_appointment') }}
                        </x-ui.button>
                    @elseif($contactPhone)
                        <x-ui.button href="tel:{{ $contactPhone }}" size="lg" icon="phone" class="w-full sm:w-auto">
                            {{ __('services.show.call', ['phone' => $contactPhone]) }}
                        </x-ui.button>
                    @endif
                @else
                    <x-ui.button href="{{ route('customer.register') }}" size="lg" icon-right="arrow-right" class="w-full sm:w-auto">
                        {{ __('services.show.register_to_book') }}
                    </x-ui.button>
                @endauth
            </div>
        </div>
    </x-layout.section>

    {{-- Body Content (kept — see the same guard's comment near the top of this file) --}}
    @if($service->body && trim(strip_tags($service->body)))
        <x-layout.section spacing="sm">
            <div class="max-w-3xl mx-auto prose prose-lg prose-registro">
                {!! clean($service->body) !!}
            </div>
        </x-layout.section>
    @endif

    {{-- Builder Blocks --}}
    @if($service->content)
        @php app(\App\Support\Cms\LinkResolver::class)->warmBlocks($service->content); @endphp
        @foreach($service->content as $block)
            @php $blockType = $block['type'] ?? ''; @endphp

            @if($blockType === 'text_block')
                <x-content-blocks.text-block :data="$block['data']" />
            @elseif($blockType === 'service_features')
                <x-content-blocks.service-features
                    :heading="$block['data']['heading'] ?? __('services.show.default_features_heading')"
                    :layout="$block['data']['layout'] ?? 'simple'"
                    :service="$service"
                />
            @elseif($blockType === 'content_grid')
                <x-content-blocks.content-grid :data="$block['data']" />
            @elseif($blockType === 'image' && !empty($block['data']['image']))
                <x-layout.section spacing="sm">
                    <div class="max-w-4xl mx-auto">
                        <x-media.image :src="$block['data']['image']" :alt="$block['data']['alt'] ?? ''" rounded="xl" />
                        @if(!empty($block['data']['caption']))
                            <p class="text-sm text-text-muted text-center mt-3">{{ $block['data']['caption'] }}</p>
                        @endif
                    </div>
                </x-layout.section>
            @elseif($blockType === 'quote')
                <x-layout.section spacing="sm">
                    <blockquote class="max-w-3xl mx-auto border-l-4 border-brand pl-6 py-4">
                        <p class="text-xl text-text-secondary italic leading-relaxed">{{ $block['data']['quote'] }}</p>
                        @if(!empty($block['data']['author']))
                            <footer class="mt-4 text-sm text-text-muted">
                                <strong class="text-text-primary">{{ $block['data']['author'] }}</strong>
                                @if(!empty($block['data']['author_title']))
                                    <span> — {{ $block['data']['author_title'] }}</span>
                                @endif
                            </footer>
                        @endif
                    </blockquote>
                </x-layout.section>
            @elseif($blockType === 'cta' && !empty($block['data']['heading']))
                <x-layout.section spacing="sm">
                    <x-ui.card class="max-w-3xl mx-auto text-center bg-brand-subtle">
                        <h3 class="text-2xl font-bold text-text-primary mb-3">{{ $block['data']['heading'] }}</h3>
                        @if(!empty($block['data']['description']))
                            <p class="text-text-secondary mb-6">{{ $block['data']['description'] }}</p>
                        @endif
                        @if(!empty($block['data']['button_url']) && ($ctaHref = app(\App\Support\Cms\LinkResolver::class)->href($block['data'], 'button_url')) !== null)
                            <x-ui.button href="{{ $ctaHref }}" icon-right="arrow-right">
                                {{ $block['data']['button_text'] ?? __('services.show.learn_more') }}
                            </x-ui.button>
                        @endif
                    </x-ui.card>
                </x-layout.section>
            @endif
        @endforeach
    @endif

    {{-- Related Services --}}
    @if($relatedServices->count() > 0)
        <x-layout.section>
            <h2 class="text-2xl font-bold text-text-primary mb-8 text-center">{{ __('services.show.related_services') }}</h2>
            <x-layout.grid cols="3" gap="8">
                @foreach($relatedServices as $related)
                    <x-ui.card hover href="{{ $related->publicUrl() }}" class="group">
                        @if($related->featured_image)
                            <div class="-mx-6 -mt-6 mb-4 overflow-hidden rounded-t-xl">
                                <x-media.image :src="$related->featured_image" :alt="$related->name" aspect="16/9" rounded="none" />
                            </div>
                        @endif
                        <h3 class="font-semibold text-text-primary group-hover:text-brand transition-colors">{{ $related->name }}</h3>
                        @if($related->price)
                            <p class="text-sm text-text-muted mt-1">{{ __('common.from') }} {{ number_format($related->price, 0, ',', ' ') }} {{ __('common.currency') }}</p>
                        @endif
                    </x-ui.card>
                @endforeach
            </x-layout.grid>
        </x-layout.section>
    @endif
@endif

@endsection

@push('scripts')
<script>
(function () {
    var b = document.body;
    b.dataset.serviceSlug = @json($service->slug);
    b.dataset.serviceId = '{{ $service->id }}';
    b.dataset.servicePrice = '{{ $service->price_on_request ? 0 : (float) ($service->price ?? $service->price_per_day ?? 0) }}';
})();
</script>
@endpush

@if($isRental)
@push('scripts')
<script>
function availabilityCalendar({ apiUrl, today, currentYear, currentMonth, pricePerDay, pricePerDayLong, thresholdDays, pricePerWeek, depositAmount, selectedLocationId }) {
    return {
        // ── State ─────────────────────────────────────────────────
        year:         currentYear,
        month:        currentMonth,   // 1-indexed
        today:        today,          // "YYYY-MM-DD"
        loading:      true,
        data:         {},             // { "YYYY-MM-DD": { status, available_quantity } }
        selectedStart: null,          // "YYYY-MM-DD" or null
        selectedEnd:   null,          // "YYYY-MM-DD" or null
        rangeAvailableQty: null,      // int or null (from AJAX)
        rangeChecking: false,         // loading state
        // Faza 5.4 (86cbahqgh) — the branch selected server-side when this page
        // rendered (see selectedLocationId in the x-data call above). Sent on
        // every AJAX fetch below so the calendar/range-check agree with the
        // badge rendered above them for the SAME branch, instead of silently
        // falling back to the tenant-wide total RentalBookingController uses
        // when the param is absent (kontrakt-dostepnosci.md).
        selectedLocationId: selectedLocationId ?? null,

        pricePerDay:     pricePerDay ?? 0,
        pricePerDayLong: pricePerDayLong ?? 0,
        thresholdDays:   thresholdDays ?? 0,
        pricePerWeek:    pricePerWeek ?? 0,
        depositAmount:   depositAmount ?? 0,

        get rentalDays() {
            if (!this.selectedStart || !this.selectedEnd) return 0;
            const s = new Date(this.selectedStart + 'T00:00:00');
            const e = new Date(this.selectedEnd + 'T00:00:00');
            return Math.max(0, Math.round((e - s) / 86400000) + 1);
        },
        get unitPrice() {
            if (this.pricePerDayLong > 0 && this.thresholdDays > 0 && this.rentalDays >= this.thresholdDays) return this.pricePerDayLong;
            return this.pricePerDay;
        },
        get totalPrice() {
            if (this.rentalDays <= 0) return 0;
            if (this.pricePerWeek > 0 && this.rentalDays >= 7) {
                const wpd = this.pricePerWeek / 7;
                if (wpd < this.unitPrice) {
                    return Math.floor(this.rentalDays / 7) * this.pricePerWeek + (this.rentalDays % 7) * this.unitPrice;
                }
            }
            return this.unitPrice * this.rentalDays;
        },
        get isDiscounted() {
            return this.pricePerDayLong > 0 && this.thresholdDays > 0 && this.rentalDays >= this.thresholdDays;
        },
        formatPrice(v) { return v.toFixed(2).replace('.', ',').replace(/\B(?=(\d{3})+(?!\d))/g, ' '); },

        get canBook() {
            return this.selectedStart && this.selectedEnd && this.rangeAvailableQty > 0 && !this.rangeChecking;
        },
        // ── Date selection ───────────────────────────────────────
        selectDate(dateStr) {
            if (!this.selectedStart || (this.selectedStart && this.selectedEnd)) {
                this.selectedStart = dateStr;
                this.selectedEnd = null;
            } else if (dateStr === this.selectedStart) {
                this.selectedEnd = dateStr; // single-day rental
            } else if (dateStr < this.selectedStart) {
                this.selectedEnd = this.selectedStart;
                this.selectedStart = dateStr;
            } else {
                this.selectedEnd = dateStr;
            }
        },
        isInRange(dateStr) {
            if (!this.selectedStart) return false;
            if (!this.selectedEnd) return dateStr === this.selectedStart;
            return dateStr >= this.selectedStart && dateStr <= this.selectedEnd;
        },
        selectionClass(dateStr) {
            if (!dateStr || !this.selectedStart) return '';
            const isStart = dateStr === this.selectedStart;
            const isEnd   = dateStr === this.selectedEnd;
            const inRange = this.isInRange(dateStr);
            if (!inRange) return '';
            // Single day (start === end or no end yet)
            if (isStart && (!this.selectedEnd || isEnd)) return 'bg-brand text-white rounded-lg shadow-md';
            // Start of range
            if (isStart) return 'bg-brand text-white rounded-l-lg shadow-sm';
            // End of range
            if (isEnd) return 'bg-brand text-white rounded-r-lg shadow-sm';
            // Mid range — solid visible band
            return 'bg-brand/50 text-white font-bold rounded-none';
        },

        // ── Computed: heading label ────────────────────────────────
        get headingLabel() {
            const d = new Date(this.year, this.month - 1, 1);
            const raw = d.toLocaleDateString(@js(str_replace('_', '-', app()->getLocale())), { month: 'long', year: 'numeric' });
            // Capitalise first letter (toLocaleDateString returns lowercase in pl)
            return raw.charAt(0).toUpperCase() + raw.slice(1);
        },

        // ── Computed: disable prev nav when already at current month ─
        get isPrevDisabled() {
            const [ty, tm] = this.today.split('-').map(Number);
            return this.year < ty || (this.year === ty && this.month <= tm);
        },

        // ── Computed: day cells for the grid ──────────────────────
        get dayCells() {
            const daysInMonth  = new Date(this.year, this.month, 0).getDate();
            // Monday-first: 0=Mon … 6=Sun
            const firstDayRaw  = new Date(this.year, this.month - 1, 1).getDay();
            const leadingBlanks = (firstDayRaw + 6) % 7; // 0=Mon offset

            const cells = [];

            // Leading blank cells
            for (let i = 0; i < leadingBlanks; i++) {
                cells.push({ day: null, classes: '', dayClasses: '', ariaLabel: null, ariaDisabled: null, ariaCurrent: null, showBadge: false, availableQty: null });
            }

            for (let d = 1; d <= daysInMonth; d++) {
                const mm   = String(this.month).padStart(2, '0');
                const dd   = String(d).padStart(2, '0');
                const key  = `${this.year}-${mm}-${dd}`;
                const info = this.data[key] ?? null;

                const isToday = key === this.today;
                const isPast  = key < this.today;
                const status  = info?.status ?? (isPast ? 'unavailable' : 'available');
                const qty     = info?.available_quantity ?? null;

                // Build classes
                const clickable = !isPast && status !== 'unavailable';
                let cellCls = clickable ? 'cursor-pointer ' : 'cursor-default ';
                let dayTextCls = '';

                if (isPast) {
                    cellCls    += 'opacity-40 ';
                    dayTextCls += 'line-through ';
                }

                if (status === 'available' && !isPast) {
                    cellCls += 'bg-success/30 text-success font-semibold ';
                } else if (status === 'partial' && !isPast) {
                    cellCls += 'bg-warning/30 text-warning font-semibold ';
                } else if (!isPast) {
                    cellCls += 'bg-surface-sunken text-text-muted cursor-not-allowed ';
                } else {
                    cellCls += 'text-text-muted ';
                }

                // Today — thick ring, clearly visible
                if (isToday) {
                    cellCls += 'ring-2 ring-brand ring-offset-2 ';
                }

                // Aria
                const statusLabel = status === 'available' ? @js(__('services.show.cell_available'))
                    : status === 'partial' ? @js(__('services.show.cell_partial')).replace(':count', qty)
                    : @js(__('services.show.cell_unavailable'));
                const ariaLabel = `${new Date(this.year, this.month - 1, d).toLocaleDateString(@js(str_replace('_', '-', app()->getLocale())), { day: 'numeric', month: 'long', year: 'numeric' })}, ${statusLabel}`;

                cells.push({
                    day:          d,
                    dateStr:      key,
                    clickable,
                    classes:      cellCls.trim(),
                    dayClasses:   dayTextCls.trim(),
                    ariaLabel,
                    ariaDisabled: status === 'unavailable' ? 'true' : null,
                    ariaCurrent:  isToday ? 'date' : null,
                    showBadge:    status === 'partial' && qty !== null && !isPast,
                    availableQty: qty,
                });
            }

            // Trailing blanks to complete last row (always render full 6-row grid for stable height)
            const totalCells = 42;
            while (cells.length < totalCells) {
                cells.push({ day: null, classes: '', dayClasses: '', ariaLabel: null, ariaDisabled: null, ariaCurrent: null, showBadge: false, availableQty: null });
            }

            return cells;
        },

        // ── Lifecycle ─────────────────────────────────────────────
        init() {
            this.fetchMonth();
            this.$watch('selectedEnd', (val) => {
                if (val) {
                    this.checkRangeAvailability();
                    this.$dispatch('calendar:date-selected', { slug: document.body.dataset.serviceSlug ?? null });
                } else {
                    this.rangeAvailableQty = null;
                }
            });
        },

        async checkRangeAvailability() {
            if (!this.selectedStart || !this.selectedEnd) return;
            this.rangeChecking = true;
            this.rangeAvailableQty = null;
            try {
                let url = `{{ route('rental.availability', $service) }}?start_date=${this.selectedStart}&end_date=${this.selectedEnd}`;
                if (this.selectedLocationId !== null) url += `&location_id=${this.selectedLocationId}`;
                const res = await fetch(url, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                if (!res.ok) throw new Error();
                const json = await res.json();
                this.rangeAvailableQty = json.available_quantity;
            } catch { this.rangeAvailableQty = 0; }
            finally { this.rangeChecking = false; }
        },

        // ── Navigation ────────────────────────────────────────────
        prevMonth() {
            if (this.isPrevDisabled) return;
            if (this.month === 1) { this.year--; this.month = 12; }
            else                  { this.month--; }
            this.fetchMonth();
        },

        nextMonth() {
            if (this.month === 12) { this.year++; this.month = 1; }
            else                   { this.month++; }
            this.fetchMonth();
        },

        // ── Data fetch ────────────────────────────────────────────
        async fetchMonth() {
            this.loading = true;
            let url = `${apiUrl}?year=${this.year}&month=${this.month}`;
            if (this.selectedLocationId !== null) url += `&location_id=${this.selectedLocationId}`;
            try {
                const res = await fetch(url, {
                    headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                });
                if (!res.ok) throw new Error(`HTTP ${res.status}`);
                const raw = await res.json();
                // Normalise: handle both flat { "YYYY-MM-DD": {...} } response shapes
                this.data = raw;
            } catch (e) {
                // Graceful degradation: leave data empty, cells render as default
                this.data = {};
            } finally {
                this.loading = false;
            }
        },
    };
}
</script>
@endpush
@endif
