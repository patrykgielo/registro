{{--
    "Zadzwoń" / "Zapytaj" fixed at the bottom of a phone screen. Rendered by the layout after the content, so it
    knows what the page already printed: its own dialog (product page), an inquiry block, or neither.
    Behaviour: resources/js/contact-dock.js. Height and the free space for it: --dock-height in app.css.
--}}
@props([
    'chrome',
])

@php
    $hasModal = request()->attributes->has('storefront.inquiry_modal');
    $blockId = $hasModal ? null : request()->attributes->get('storefront.inquiry_block');

    $button = 'inline-flex h-12 min-w-0 flex-1 cursor-pointer items-center justify-center gap-2 rounded-xl px-4 max-[360px]:px-2 text-base font-medium transition duration-200 ease-out focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand motion-reduce:transition-none';
    $primary = $button.' bg-(--brand-fill,var(--color-brand)) text-(--brand-on-fill,var(--color-text-inverse)) hover:brightness-90 active:brightness-90';
@endphp

<div
    x-data="contactDock"
    role="region"
    aria-label="{{ __('storefront.dock.label') }}"
    class="contact-dock fixed inset-x-0 bottom-0 z-[var(--z-sticky)] flex h-(--dock-height) items-start gap-3 max-[360px]:gap-2 border-t border-border bg-surface-raised px-4 max-[360px]:px-3 pt-3 pb-[calc(0.75rem+env(safe-area-inset-bottom,0px))] md:hidden print:hidden"
>
    @if($chrome->canCall)
        <a
            href="{{ $chrome->phoneHref }}"
            class="{{ $button }} border border-border-strong bg-surface-raised text-text-primary hover:bg-surface-sunken active:bg-surface-sunken"
            aria-label="{{ __('storefront.contact_bar.call_label', ['phone' => $chrome->phone]) }}"
        >
            <x-heroicon-m-phone class="h-5 w-5 shrink-0 max-[360px]:hidden" aria-hidden="true" />
            <span class="truncate">{{ __('storefront.dock.call') }}</span>
        </a>
    @endif

    @if($chrome->canAsk)
        @if($blockId !== null)
            <a href="#{{ $blockId }}" @click.prevent="toForm(@js($blockId))" class="{{ $primary }}">
                <x-heroicon-m-chat-bubble-left-ellipsis class="h-5 w-5 shrink-0 max-[360px]:hidden" aria-hidden="true" />
                <span class="truncate">{{ __('storefront.dock.ask') }}</span>
            </a>
        @else
            <button type="button" x-cloak @click="openDialog($el)" class="{{ $primary }}" aria-haspopup="dialog">
                <x-heroicon-m-chat-bubble-left-ellipsis class="h-5 w-5 shrink-0 max-[360px]:hidden" aria-hidden="true" />
                <span class="truncate">{{ __('storefront.dock.ask') }}</span>
            </button>
        @endif
    @endif
</div>

{{-- General dialog, without the equipment list: it would weigh down every page --}}
@if($chrome->canAsk && ! $hasModal && $blockId === null)
    <x-inquiry.modal
        :action="route('inquiry.store')"
        :title="__('storefront.ask_modal.title')"
        :message-required="true"
        :success-phone="$chrome->phone"
        :success-phone-href="$chrome->phoneHref"
    >
        <x-slot:intro>{{ __('storefront.ask_modal.intro') }}</x-slot:intro>
    </x-inquiry.modal>
@endif
