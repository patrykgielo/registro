{{--
    The inquiry dialog, one per page: the product's own, or the general one of the contact dock.
    Opened by the "open-inquiry-modal" window event; x-trap returns the focus to what had it.
--}}
@props([
    'action',
    'title',
    'messageRequired' => false,
    'successPhone' => null,
    'successPhoneHref' => null,
    'intro' => null,
])

@php
    // Read by the contact dock, so it does not print a second dialog
    request()->attributes->set('storefront.inquiry_modal', true);
@endphp

<div x-data>
    <template x-teleport="body">
        <div
            x-data="{ open: false }"
            x-on:open-inquiry-modal.window="open = true"
            x-on:keydown.escape.window="open = false"
            x-show="open"
            x-cloak
            role="dialog"
            aria-modal="true"
            aria-labelledby="inquiry-modal-title"
            class="fixed inset-0 z-[var(--z-modal)] flex items-center justify-center px-4"
            x-transition:enter="transition ease-out duration-200"
            x-transition:enter-start="opacity-0"
            x-transition:enter-end="opacity-100"
            x-transition:leave="transition ease-in duration-150"
            x-transition:leave-start="opacity-100"
            x-transition:leave-end="opacity-0"
        >
            {{-- Backdrop --}}
            <div class="absolute inset-0 bg-surface-overlay" @click="open = false" aria-hidden="true"></div>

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
                <div class="flex items-center justify-between gap-3 border-b border-border px-6 py-3">
                    <h2 class="text-base font-semibold text-text-primary" id="inquiry-modal-title">
                        {{ $title }}
                    </h2>
                    <button
                        @click="open = false"
                        type="button"
                        class="flex min-h-11 min-w-11 shrink-0 cursor-pointer items-center justify-center rounded-lg text-text-muted hover:text-text-primary hover:bg-surface-sunken transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
                        aria-label="{{ __('services.show.close_dialog') }}"
                    >
                        <x-heroicon-m-x-mark class="h-5 w-5" />
                    </button>
                </div>

                <div class="px-6 py-5">
                    @if($intro !== null)
                        <p class="text-sm text-text-muted mb-5">{{ $intro }}</p>
                    @endif

                    <x-inquiry.form
                        :action="$action"
                        title-id="inquiry-modal-title"
                        :message-required="$messageRequired"
                        :success-phone="$successPhone"
                        :success-phone-href="$successPhoneHref"
                        x-on:open-inquiry-modal.window="reset()"
                    />
                </div>
            </div>
        </div>
    </template>
</div>
