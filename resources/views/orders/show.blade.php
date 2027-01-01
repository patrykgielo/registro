@extends('layouts.app')

@php
    $statusConfig = [
        'pending_payment' => ['bg-warning/10',    'text-warning',   'ring-warning/20',   __('orders.status.pending_payment')],
        'awaiting_confirmation' => ['bg-warning/10', 'text-warning', 'ring-warning/20', __('orders.status.awaiting_confirmation')],
        'paid'            => ['bg-success/10',    'text-success',   'ring-success/20',   __('orders.status.paid')],
        'confirmed'       => ['bg-success/10',    'text-success',   'ring-success/20',   __('orders.status.confirmed')],
        'in_progress'     => ['bg-info/10',       'text-info',      'ring-info/20',      __('orders.status.in_progress')],
        'completed'       => ['bg-surface-sunken', 'text-text-muted', 'ring-border',     __('orders.status.completed')],
        'cancelled'       => ['bg-error/10',      'text-error',     'ring-error/20',     __('orders.status.cancelled')],
        'refunded'        => ['bg-brand-subtle',  'text-brand',     'ring-brand/20',     __('orders.status.refunded')],
    ];

    [$statusBg, $statusText, $statusRing, $statusLabel] =
        $statusConfig[$order->displayStatus()] ?? ['bg-surface-sunken', 'text-text-muted', 'ring-border', __('orders.status.unknown')];
@endphp

@section('content')

{{-- Page header --}}
<x-layout.section spacing="sm" class="bg-surface-sunken">
    <x-layout.container>
        <div class="flex items-center gap-3">
            <a
                href="{{ route('orders.index') }}"
                class="inline-flex items-center justify-center h-8 w-8 rounded-lg text-text-muted
                       hover:text-text-primary hover:bg-surface-raised border border-transparent hover:border-border
                       transition-all duration-200 ease-out
                       focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand/50 focus-visible:ring-offset-2"
                aria-label="{{ __('orders.back_to_orders') }}"
            >
                <x-heroicon-m-arrow-left class="h-4 w-4" aria-hidden="true" />
            </a>
            <div class="flex flex-wrap items-center gap-3 min-w-0">
                <h1 class="text-3xl font-bold text-text-primary tracking-tight">
                    {!! __('orders.show.title', ['number' => '<span class="tabular-nums">#'.e($order->order_number).'</span>']) !!}
                </h1>
                <span
                    class="inline-flex items-center rounded-full px-2.5 py-1 text-xs font-medium ring-1 ring-inset
                           {{ $statusBg }} {{ $statusText }} {{ $statusRing }}"
                    role="status"
                    aria-label="{{ __('orders.show.status_aria', ['status' => $statusLabel]) }}"
                >
                    {{ $statusLabel }}
                </span>
            </div>
        </div>
        <p class="mt-1.5 ml-11 text-sm text-text-muted">
            <time datetime="{{ $order->created_at->toIso8601String() }}">
                {{ $order->created_at->format('d.m.Y H:i') }}
            </time>
            @if($order->paid_at)
                &middot;
                {{ __('orders.show.paid_at') }}
                <time datetime="{{ $order->paid_at->toIso8601String() }}">
                    {{ $order->paid_at->format('d.m.Y H:i') }}
                </time>
            @endif
            @if($order->cancelled_at)
                &middot;
                {{ __('orders.show.cancelled_at') }}
                <time datetime="{{ $order->cancelled_at->toIso8601String() }}">
                    {{ $order->cancelled_at->format('d.m.Y H:i') }}
                </time>
            @endif
        </p>
    </x-layout.container>
</x-layout.section>

{{-- Main content --}}
<x-layout.section spacing="default">
    <x-layout.container>
        <div class="grid grid-cols-1 lg:grid-cols-3 gap-8 items-start">

            {{-- ── Left column: items + contact + invoice ── --}}
            <div class="lg:col-span-2 space-y-6">

                {{-- ─── Order items ─── --}}
                <section aria-labelledby="items-heading">
                    <x-ui.card>
                        <h2 id="items-heading" class="text-base font-semibold text-text-primary mb-5">
                            {{ __('orders.show.items_heading') }}
                        </h2>

                        {{-- Desktop table --}}
                        <div class="hidden sm:block overflow-x-auto -mx-1">
                            <table class="w-full text-sm" aria-label="{{ __('orders.show.items_label') }}">
                                <thead>
                                    <tr class="border-b border-border">
                                        <th scope="col"
                                            class="pb-3 text-left text-xs font-semibold text-text-muted uppercase tracking-wider px-1">
                                            {{ __('orders.show.col_service') }}
                                        </th>
                                        <th scope="col"
                                            class="pb-3 text-left text-xs font-semibold text-text-muted uppercase tracking-wider px-1">
                                            {{ __('orders.show.col_period') }}
                                        </th>
                                        <th scope="col"
                                            class="pb-3 text-right text-xs font-semibold text-text-muted uppercase tracking-wider px-1">
                                            {{ __('orders.show.col_quantity') }}
                                        </th>
                                        <th scope="col"
                                            class="pb-3 text-right text-xs font-semibold text-text-muted uppercase tracking-wider px-1">
                                            {{ __('orders.show.col_unit_price') }}
                                        </th>
                                        <th scope="col"
                                            class="pb-3 text-right text-xs font-semibold text-text-muted uppercase tracking-wider px-1">
                                            {{ __('orders.show.col_line_total') }}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-border">
                                    @foreach($order->items as $item)
                                        <tr>
                                            <td class="py-3.5 px-1 font-medium text-text-primary">
                                                {{ $item->service_name }}
                                            </td>
                                            <td class="py-3.5 px-1 text-text-secondary">
                                                @if($item->start_date && $item->end_date)
                                                    <dl class="space-y-0.5">
                                                        <div class="flex items-center gap-1.5">
                                                            <x-heroicon-m-calendar-days
                                                                class="h-3.5 w-3.5 text-text-muted shrink-0"
                                                                aria-hidden="true" />
                                                            <dt class="sr-only">{{ __('cart.rental_period') }}</dt>
                                                            <dd class="text-xs tabular-nums">
                                                                <time datetime="{{ \Carbon\Carbon::parse($item->start_date)->toDateString() }}">
                                                                    {{ \Carbon\Carbon::parse($item->start_date)->format('d.m.Y') }}
                                                                </time>
                                                                <span aria-hidden="true"> &ndash; </span>
                                                                <time datetime="{{ \Carbon\Carbon::parse($item->end_date)->toDateString() }}">
                                                                    {{ \Carbon\Carbon::parse($item->end_date)->format('d.m.Y') }}
                                                                </time>
                                                            </dd>
                                                        </div>
                                                        @if($item->rental_days)
                                                            <div class="flex items-center gap-1.5">
                                                                <x-heroicon-m-clock
                                                                    class="h-3.5 w-3.5 text-text-muted shrink-0"
                                                                    aria-hidden="true" />
                                                                <dt class="sr-only">{{ __('cart.days_label') }}</dt>
                                                                <dd class="text-xs text-text-muted">
                                                                    {{ trans_choice('common.days', $item->rental_days) }}
                                                                </dd>
                                                            </div>
                                                        @endif
                                                    </dl>
                                                @else
                                                    <span class="text-text-muted text-xs">&mdash;</span>
                                                @endif
                                            </td>
                                            <td class="py-3.5 px-1 text-right text-text-secondary tabular-nums">
                                                {{ $item->quantity }}
                                            </td>
                                            <td class="py-3.5 px-1 text-right text-text-secondary tabular-nums">
                                                {{ \App\Support\Storefront\RentalLinePrice::rate($item) }}
                                            </td>
                                            <td class="py-3.5 px-1 text-right font-semibold text-text-primary tabular-nums">
                                                {{ number_format($item->total_price, 2, ',', ' ') }}&nbsp;{{ __('common.currency') }}
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        {{-- Mobile: item cards --}}
                        <div class="sm:hidden space-y-3" role="list" aria-label="{{ __('orders.show.items_label') }}">
                            @foreach($order->items as $item)
                                <article class="rounded-lg border border-border p-3.5" role="listitem">
                                    <div class="flex items-start justify-between gap-3 mb-2">
                                        <p class="text-sm font-semibold text-text-primary">
                                            {{ $item->service_name }}
                                        </p>
                                        <span class="shrink-0 text-sm font-bold text-text-primary tabular-nums">
                                            {{ number_format($item->total_price, 2, ',', ' ') }}&nbsp;{{ __('common.currency') }}
                                        </span>
                                    </div>

                                    <dl class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-text-secondary">
                                        @if($item->start_date && $item->end_date)
                                            <div class="flex items-center gap-1">
                                                <x-heroicon-m-calendar-days class="h-3.5 w-3.5 text-text-muted shrink-0" aria-hidden="true" />
                                                <dt class="sr-only">{{ __('orders.show.col_period') }}</dt>
                                                <dd class="tabular-nums">
                                                    <time datetime="{{ \Carbon\Carbon::parse($item->start_date)->toDateString() }}">
                                                        {{ \Carbon\Carbon::parse($item->start_date)->format('d.m.Y') }}
                                                    </time>
                                                    <span aria-hidden="true"> &ndash; </span>
                                                    <time datetime="{{ \Carbon\Carbon::parse($item->end_date)->toDateString() }}">
                                                        {{ \Carbon\Carbon::parse($item->end_date)->format('d.m.Y') }}
                                                    </time>
                                                </dd>
                                            </div>
                                        @endif
                                        <div class="flex items-center gap-1">
                                            <dt class="text-text-muted">{{ __('orders.show.quantity_colon') }}</dt>
                                            <dd class="tabular-nums">{{ $item->quantity }} {{ __('common.pcs') }}</dd>
                                        </div>
                                        <div class="flex items-center gap-1">
                                            <dt class="text-text-muted">{{ __('orders.show.price_colon') }}</dt>
                                            <dd class="tabular-nums">{{ \App\Support\Storefront\RentalLinePrice::rate($item) }}</dd>
                                        </div>
                                    </dl>
                                </article>
                            @endforeach
                        </div>
                    </x-ui.card>
                </section>

                {{-- ─── Rental extension requests ─── --}}
                @if($rentalExtensionEnabled && in_array($order->status, ['paid', 'confirmed', 'in_progress']))
                    <section aria-labelledby="extension-heading">
                        <x-ui.card>
                            <h2 id="extension-heading" class="text-base font-semibold text-text-primary mb-5">
                                {{ __('orders.extension.heading') }}
                            </h2>

                            @if(session('success'))
                                <div class="mb-4 rounded-lg bg-success/10 text-success ring-1 ring-success/20 px-4 py-3 text-sm">
                                    {{ session('success') }}
                                </div>
                            @endif

                            @foreach($order->items as $item)
                                @if($item->end_date)
                                    @php
                                        $pendingRequest  = $item->extensionRequests->first(fn($r) => $r->status === \App\Enums\ExtensionRequestStatus::Pending);
                                        $approvedRequest = $item->extensionRequests->last(fn($r)  => $r->status === \App\Enums\ExtensionRequestStatus::Approved);
                                    @endphp

                                    <div
                                        class="mb-6 last:mb-0 pb-6 last:pb-0 border-b last:border-b-0 border-border"
                                        x-data="{
                                            itemId: {{ $item->id }},
                                            newEndDate: '',
                                            availability: null,
                                            loading: false,
                                            errors: {},
                                            async checkAvailability() {
                                                if (!this.newEndDate) { this.availability = null; return; }
                                                this.loading = true;
                                                this.errors = {};
                                                try {
                                                    const resp = await fetch('{{ route('orders.extension.check', [$order, $item]) }}?new_end_date=' + this.newEndDate, {
                                                        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
                                                    });
                                                    if (resp.status === 422) {
                                                        const json = await resp.json();
                                                        this.errors = json.errors || {};
                                                        this.availability = null;
                                                    } else {
                                                        this.availability = await resp.json();
                                                    }
                                                } catch(e) {
                                                    this.availability = null;
                                                } finally {
                                                    this.loading = false;
                                                }
                                            }
                                        }"
                                    >
                                        <p class="text-sm font-medium text-text-primary mb-2">
                                            {{ $item->service_name }}
                                            <span class="text-text-muted font-normal ml-1">
                                                {{ __('orders.extension.until', ['date' => $item->end_date->format('d.m.Y')]) }}
                                            </span>
                                        </p>

                                        @if($pendingRequest)
                                            <div class="rounded-lg bg-warning/10 text-warning ring-1 ring-warning/20 px-4 py-3 text-sm flex items-start gap-2">
                                                <x-heroicon-m-clock class="h-4 w-4 shrink-0 mt-0.5" aria-hidden="true" />
                                                <span>
                                                    {!! __('orders.extension.pending', ['date' => '<strong>'.e($pendingRequest->requested_end_date->format('d.m.Y')).'</strong>']) !!}
                                                </span>
                                            </div>
                                        @else
                                            @if($approvedRequest)
                                                <div class="rounded-lg bg-success/10 text-success ring-1 ring-success/20 px-4 py-3 text-sm flex items-start gap-2 mb-3">
                                                    <x-heroicon-m-check-circle class="h-4 w-4 shrink-0 mt-0.5" aria-hidden="true" />
                                                    <span>{{ __('orders.extension.approved', ['date' => $approvedRequest->requested_end_date->format('d.m.Y')]) }}</span>
                                                </div>
                                            @endif

                                            <form
                                                method="POST"
                                                action="{{ route('orders.extension.store', [$order, $item]) }}"
                                                class="mt-3"
                                            >
                                                @csrf
                                                <div class="flex flex-col sm:flex-row gap-3">
                                                    <div class="flex-1">
                                                        <label for="new_end_date_{{ $item->id }}" class="sr-only">
                                                            {{ __('orders.extension.new_end_date') }}
                                                        </label>
                                                        <input
                                                            id="new_end_date_{{ $item->id }}"
                                                            name="new_end_date"
                                                            type="date"
                                                            min="{{ $item->end_date->copy()->addDay()->toDateString() }}"
                                                            x-model="newEndDate"
                                                            @change="checkAvailability()"
                                                            class="w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-text-primary
                                                                   focus:outline-none focus:ring-2 focus:ring-brand/50 focus:border-brand
                                                                   transition-colors duration-200"
                                                            required
                                                        >
                                                        @error('new_end_date')
                                                            <p class="mt-1 text-xs text-error">{{ $message }}</p>
                                                        @enderror
                                                    </div>

                                                    <button
                                                        type="submit"
                                                        :disabled="loading || !availability?.can_extend"
                                                        class="shrink-0 inline-flex items-center justify-center gap-2 rounded-lg px-4 py-2 text-sm font-medium
                                                               bg-brand text-white
                                                               hover:bg-brand-hover
                                                               disabled:opacity-50 disabled:cursor-not-allowed
                                                               focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand/50 focus-visible:ring-offset-2
                                                               transition-all duration-150 ease-out"
                                                    >
                                                        <x-heroicon-m-arrow-path-rounded-square class="h-4 w-4 shrink-0" aria-hidden="true" />
                                                        {{ __('orders.extension.submit') }}
                                                    </button>
                                                </div>

                                                {{-- Availability feedback --}}
                                                <div x-show="availability !== null" class="mt-2 text-sm" x-cloak>
                                                    <template x-if="availability?.can_extend">
                                                        <p class="text-success flex items-center gap-1.5">
                                                            <x-heroicon-m-check-circle class="h-4 w-4 shrink-0" aria-hidden="true" />
                                                            <span>
                                                                {!! __('orders.extension.available', [
                                                                    'days' => '<span x-text="availability.additional_days"></span>',
                                                                    'amount' => '+<span x-text="parseFloat(availability.estimated_amount).toFixed(2).replace(\'.\', \',\')"></span>&nbsp;'.e(__('common.currency')),
                                                                ]) !!}
                                                            </span>
                                                        </p>
                                                    </template>
                                                    <template x-if="availability && !availability.can_extend">
                                                        <p class="text-error flex items-center gap-1.5">
                                                            <x-heroicon-m-x-circle class="h-4 w-4 shrink-0" aria-hidden="true" />
                                                            {{ __('orders.extension.unavailable') }}
                                                        </p>
                                                    </template>
                                                </div>

                                                <div x-show="loading" class="mt-2 text-xs text-text-muted" x-cloak>
                                                    {{ __('orders.extension.checking') }}
                                                </div>

                                                <div class="mt-3">
                                                    <label for="customer_notes_{{ $item->id }}" class="text-xs text-text-muted">
                                                        {{ __('orders.extension.note') }}
                                                    </label>
                                                    <textarea
                                                        id="customer_notes_{{ $item->id }}"
                                                        name="customer_notes"
                                                        rows="2"
                                                        maxlength="500"
                                                        placeholder="{{ __('orders.extension.note_placeholder') }}"
                                                        class="mt-1 w-full rounded-lg border border-border bg-surface px-3 py-2 text-sm text-text-primary
                                                               placeholder:text-text-muted
                                                               focus:outline-none focus:ring-2 focus:ring-brand/50 focus:border-brand
                                                               transition-colors duration-200 resize-none"
                                                    ></textarea>
                                                </div>
                                            </form>
                                        @endif
                                    </div>
                                @endif
                            @endforeach
                        </x-ui.card>
                    </section>
                @endif

                {{-- ─── Contact details ─── --}}
                <section aria-labelledby="contact-heading">
                    <x-ui.card>
                        <h2 id="contact-heading" class="text-base font-semibold text-text-primary mb-5">
                            {{ __('orders.contact_heading') }}
                        </h2>

                        <dl class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
                            <div>
                                <dt class="text-xs font-medium text-text-muted uppercase tracking-wider mb-1">
                                    {{ __('orders.full_name') }}
                                </dt>
                                <dd class="text-text-primary font-medium">
                                    {{ $order->customer_first_name }} {{ $order->customer_last_name }}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-xs font-medium text-text-muted uppercase tracking-wider mb-1">
                                    {{ __('orders.email') }}
                                </dt>
                                <dd>
                                    <a
                                        href="mailto:{{ $order->customer_email }}"
                                        class="text-brand hover:text-brand-hover
                                               focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand/50 focus-visible:rounded
                                               transition-colors duration-200"
                                    >
                                        {{ $order->customer_email }}
                                    </a>
                                </dd>
                            </div>
                            @if($order->customer_phone)
                                <div>
                                    <dt class="text-xs font-medium text-text-muted uppercase tracking-wider mb-1">
                                        {{ __('orders.phone') }}
                                    </dt>
                                    <dd>
                                        <a
                                            href="tel:{{ $order->customer_phone }}"
                                            class="text-text-primary hover:text-brand
                                                   focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand/50 focus-visible:rounded
                                                   transition-colors duration-200"
                                        >
                                            {{ $order->customer_phone }}
                                        </a>
                                    </dd>
                                </div>
                            @endif
                        </dl>
                    </x-ui.card>
                </section>

                {{-- ─── Pickup location ─── --}}
                @php
                    $pickupAddress  = $pickup['address_line'];
                    $pickupPostal   = $pickup['postal_code'];
                    $pickupCity     = $pickup['city'];
                    $pickupPhone    = $pickup['phone'];
                    // Faza 6 krok 6.5 — set only when the order carries a
                    // checkout-time pickup-location snapshot (SettingsManager::
                    // pickupDetailsFor()); null for orders predating the
                    // feature or tenants without locations, in which case
                    // this section renders exactly as before.
                    $pickupLocationName = $pickup['location_name'];
                    // $pickupLocationName included explicitly (code review, 2026-09-19):
                    // without it, a branch with a name but an empty formatted address
                    // (Location's street/city fields all blank) AND no company phone
                    // configured in Settings would hide the WHOLE section, silently
                    // dropping the one piece of information that did exist (the branch
                    // name) — the section's own job per this feature.
                    $hasPickupInfo  = $pickupAddress || $pickupCity || $pickupPhone || $pickupLocationName;
                @endphp
                @if($hasPickupInfo)
                <section aria-labelledby="pickup-heading">
                    <x-ui.card>
                        <h2 id="pickup-heading" class="text-base font-semibold text-text-primary mb-5">
                            {{ __('orders.pickup_heading') }}
                        </h2>
                        @if($pickupLocationName)
                            <p class="text-sm font-medium text-text-primary -mt-3 mb-4">
                                {{ $pickupLocationName }}
                            </p>
                        @endif
                        <dl class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
                            @if($pickupAddress || $pickupCity)
                            <div>
                                <dt class="text-xs font-medium text-text-muted uppercase tracking-wider mb-1">
                                    {{ __('orders.address') }}
                                </dt>
                                <dd class="text-text-primary">
                                    @if($pickupAddress)
                                        {{ $pickupAddress }}<br>
                                    @endif
                                    @if($pickupPostal || $pickupCity)
                                        {{ trim($pickupPostal.' '.$pickupCity) }}
                                    @endif
                                </dd>
                            </div>
                            @endif
                            @if($pickupPhone)
                            <div>
                                <dt class="text-xs font-medium text-text-muted uppercase tracking-wider mb-1">
                                    {{ __('orders.phone') }}
                                </dt>
                                <dd>
                                    <a
                                        href="tel:{{ $pickupPhone }}"
                                        class="text-text-primary hover:text-brand
                                               focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand/50 focus-visible:rounded
                                               transition-colors duration-200"
                                    >
                                        {{ $pickupPhone }}
                                    </a>
                                </dd>
                            </div>
                            @endif
                        </dl>
                    </x-ui.card>
                </section>
                @endif

                {{-- ─── Invoice details (conditional) ─── --}}
                @if($order->invoice_requested)
                    <section aria-labelledby="invoice-heading">
                        <x-ui.card>
                            <h2 id="invoice-heading" class="text-base font-semibold text-text-primary mb-5">
                                {{ __('orders.invoice_heading') }}
                            </h2>

                            <dl class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
                                @if($order->invoice_company_name)
                                    <div class="sm:col-span-2">
                                        <dt class="text-xs font-medium text-text-muted uppercase tracking-wider mb-1">
                                            {{ __('orders.company_name') }}
                                        </dt>
                                        <dd class="text-text-primary font-medium">
                                            {{ $order->invoice_company_name }}
                                        </dd>
                                    </div>
                                @endif
                                @if($order->invoice_nip)
                                    <div>
                                        <dt class="text-xs font-medium text-text-muted uppercase tracking-wider mb-1">
                                            NIP
                                        </dt>
                                        <dd class="text-text-primary tabular-nums">
                                            {{ $order->invoice_nip }}
                                        </dd>
                                    </div>
                                @endif
                                @if(($order->company_regon ?? null))
                                    <div>
                                        <dt class="text-xs font-medium text-text-muted uppercase tracking-wider mb-1">
                                            REGON
                                        </dt>
                                        <dd class="text-text-primary tabular-nums">
                                            {{ $order->company_regon }}
                                        </dd>
                                    </div>
                                @endif
                                @if(($order->company_krs ?? null))
                                    <div>
                                        <dt class="text-xs font-medium text-text-muted uppercase tracking-wider mb-1">
                                            KRS
                                        </dt>
                                        <dd class="text-text-primary tabular-nums">
                                            {{ $order->company_krs }}
                                        </dd>
                                    </div>
                                @endif
                                @if($order->invoice_street && $order->invoice_street_number)
                                    <div class="sm:col-span-2">
                                        <dt class="text-xs font-medium text-text-muted uppercase tracking-wider mb-1">
                                            {{ __('orders.street') }}
                                        </dt>
                                        <dd class="text-text-primary">
                                            {{ $order->invoice_street }} {{ $order->invoice_street_number }}
                                        </dd>
                                    </div>
                                @endif
                                @if($order->invoice_postal_code && $order->invoice_city)
                                    <div class="sm:col-span-2">
                                        <dt class="text-xs font-medium text-text-muted uppercase tracking-wider mb-1">
                                            {{ __('orders.city') }}
                                        </dt>
                                        <dd class="text-text-primary">
                                            {{ $order->invoice_postal_code }} {{ $order->invoice_city }}
                                        </dd>
                                    </div>
                                @endif
                            </dl>
                        </x-ui.card>
                    </section>
                @endif

            </div>

            {{-- ── Right column: order summary ── --}}
            <aside aria-label="{{ __('orders.summary_label') }}">
                <x-ui.card class="sticky top-[calc(var(--header-offset)+1rem)]">
                    <h2 class="text-base font-semibold text-text-primary mb-4">
                        {{ __('orders.summary') }}
                    </h2>

                    <dl class="space-y-2 text-sm">
                        @foreach($order->items as $item)
                            <div class="flex justify-between gap-3">
                                <dt class="text-text-secondary truncate min-w-0 flex-1">
                                    {{ $item->service_name }}
                                    @if($item->quantity > 1)
                                        <span class="text-text-muted"> &times;&thinsp;{{ $item->quantity }}</span>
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
                            <span class="text-sm font-medium text-text-secondary">{{ __('orders.total') }}</span>
                            <span class="text-xl font-bold text-text-primary tabular-nums">
                                {{ number_format($order->total_amount, 2, ',', ' ') }}&nbsp;{{ __('common.currency') }}
                            </span>
                        </div>
                        <p class="mt-1 text-xs text-text-muted">{{ __('orders.prices_gross') }}</p>
                    </div>

                    {{-- Status info line --}}
                    <div class="mt-5 pt-4 border-t border-border">
                        <div class="flex items-center justify-between gap-2 text-sm">
                            <span class="text-text-secondary">{{ __('orders.status_label') }}</span>
                            <span class="inline-flex items-center rounded-full px-2.5 py-1 text-xs font-medium ring-1 ring-inset
                                         {{ $statusBg }} {{ $statusText }} {{ $statusRing }}">
                                {{ $statusLabel }}
                            </span>
                        </div>
                        @if($order->paid_at)
                            <div class="flex items-center justify-between gap-2 text-sm mt-2.5">
                                <span class="text-text-secondary">{{ __('orders.show.paid_at') }}</span>
                                <time
                                    datetime="{{ $order->paid_at->toIso8601String() }}"
                                    class="text-text-muted tabular-nums text-xs"
                                >
                                    {{ $order->paid_at->format('d.m.Y H:i') }}
                                </time>
                            </div>
                        @endif

                        @if($order->awaitsOfflinePayment())
                            <div class="mt-3 rounded-lg bg-info/10 ring-1 ring-inset ring-info/20 px-3 py-2.5">
                                <p class="text-xs text-text-secondary leading-relaxed">
                                    {{ __('orders.offline_notice') }}
                                    @if($order->status === 'confirmed')
                                        {{ __('orders.offline_confirmed') }}
                                    @elseif($order->expires_at)
                                        {!! __('orders.offline_reservation', ['date' => '<time datetime="'.e($order->expires_at->toIso8601String()).'" class="font-medium tabular-nums">'.e($order->expires_at->format('d.m.Y H:i')).'</time>']) !!}
                                    @endif
                                </p>
                            </div>
                        @endif
                    </div>

                    {{-- Deposit (kaucja) — shown only when deposit_amount > 0 --}}
                    @php
                        $depositAmount = $order->deposit_amount ?? null;
                        $depositStatus = $order->deposit_status ?? null;
                        $depositBadgeConfig = [
                            'pending'        => ['bg-warning/10',      'text-warning',    'ring-warning/20',  __('orders.deposit.pending')],
                            'collected'      => ['bg-info/10',         'text-info',       'ring-info/20',     __('orders.deposit.collected')],
                            'returned'       => ['bg-success/10',      'text-success',    'ring-success/20',  __('orders.deposit.returned')],
                            'partial_return' => ['bg-info/10',         'text-info',       'ring-info/20',     __('orders.deposit.partial_return')],
                            'forfeited'      => ['bg-error/10',        'text-error',      'ring-error/20',    __('orders.deposit.forfeited')],
                        ];
                        [$depositBg, $depositText, $depositRing, $depositLabel] =
                            $depositBadgeConfig[$depositStatus ?? ''] ?? ['bg-surface-sunken', 'text-text-muted', 'ring-border', $depositStatus];
                    @endphp
                    @if($depositAmount > 0)
                        <div class="border-t border-border mt-5 pt-4">
                            <h3 class="text-sm font-semibold text-text-primary mb-3">
                                {{ __('orders.deposit_heading') }}
                            </h3>
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-sm font-medium text-text-secondary tabular-nums">
                                    {{ number_format($depositAmount, 2, ',', ' ') }}&nbsp;{{ __('common.currency') }}
                                </span>
                                @if($depositStatus && $depositStatus !== 'not_required')
                                    <span class="inline-flex items-center rounded-full px-2.5 py-1 text-xs font-medium ring-1 ring-inset
                                                 {{ $depositBg }} {{ $depositText }} {{ $depositRing }}">
                                        {{ $depositLabel }}
                                    </span>
                                @endif
                            </div>
                            <p class="mt-2 text-xs text-text-muted leading-relaxed">
                                {{ __('orders.deposit_note') }}
                            </p>
                        </div>
                    @endif

                    {{--
                        Protocol downloads — eligibility MUST come from
                        OrderProtocolPdfService, not a re-implemented
                        in_array() here: it also covers the forced-cancellation
                        edge case (in_progress -> cancelled, e.g. tenant
                        offboarding) where the handover protocol must remain
                        downloadable even though status itself is 'cancelled'.
                        See OrderProtocolPdfService::canDownloadHandoverProtocol().
                    --}}
                    @php
                        $protocolPdfService = app(\App\Services\Order\OrderProtocolPdfService::class);
                        $canDownloadHandover = $protocolPdfService->canDownloadHandoverProtocol($order);
                        $canDownloadReturn = $protocolPdfService->canDownloadReturnProtocol($order);
                    @endphp
                    @if($canDownloadHandover || $canDownloadReturn)
                        <div class="border-t border-border mt-5 pt-4 space-y-2">
                            @if($canDownloadHandover)
                                <a
                                    href="{{ route('orders.protocol.handover', $order) }}"
                                    class="w-full inline-flex items-center justify-center gap-2 rounded-lg px-4 py-2.5 text-sm font-medium
                                           text-text-primary ring-1 ring-border bg-surface
                                           hover:bg-surface-raised
                                           focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand/50 focus-visible:ring-offset-2
                                           transition-all duration-200 ease-out"
                                >
                                    <x-heroicon-m-document-arrow-down class="h-4 w-4 shrink-0" aria-hidden="true" />
                                    {{ __('orders.handover_pdf') }}
                                </a>
                            @endif
                            @if($canDownloadReturn)
                                <a
                                    href="{{ route('orders.protocol.return', $order) }}"
                                    class="w-full inline-flex items-center justify-center gap-2 rounded-lg px-4 py-2.5 text-sm font-medium
                                           text-text-primary ring-1 ring-border bg-surface
                                           hover:bg-surface-raised
                                           focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand/50 focus-visible:ring-offset-2
                                           transition-all duration-200 ease-out"
                                >
                                    <x-heroicon-m-document-arrow-down class="h-4 w-4 shrink-0" aria-hidden="true" />
                                    {{ __('orders.return_pdf') }}
                                </a>
                            @endif
                        </div>
                    @endif

                    {{-- Cancel action — only for pending_payment orders --}}
                    @if($order->status === 'pending_payment')
                        <div class="border-t border-border mt-5 pt-4">
                            <form
                                method="POST"
                                action="{{ route('orders.cancel', $order) }}"
                                onsubmit="return confirm(@js(__('orders.cancel_confirm')))"
                            >
                                @csrf
                                <button
                                    type="submit"
                                    class="w-full inline-flex items-center justify-center gap-2 rounded-lg px-4 py-2.5 text-sm font-medium
                                           text-error ring-1 ring-error/30 bg-error/5
                                           hover:bg-error/10 hover:ring-error/50
                                           focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-error/50 focus-visible:ring-offset-2
                                           transition-all duration-200 ease-out"
                                >
                                    <x-heroicon-m-x-circle class="h-4 w-4 shrink-0" aria-hidden="true" />
                                    {{ __('orders.cancel') }}
                                </button>
                            </form>
                        </div>
                    @endif
                </x-ui.card>
            </aside>

        </div>

        {{-- ── Back link ── --}}
        <div class="mt-8">
            <a
                href="{{ route('orders.index') }}"
                class="inline-flex items-center gap-2 text-sm text-text-secondary
                       hover:text-text-primary
                       focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand/50 focus-visible:rounded
                       transition-colors duration-200"
            >
                <x-heroicon-m-arrow-left class="h-4 w-4 shrink-0" aria-hidden="true" />
                {{ __('orders.back_to_orders') }}
            </a>
        </div>

    </x-layout.container>
</x-layout.section>

@endsection
