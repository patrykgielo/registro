@props([
    'name' => 'drawer',
    'side' => 'right',
    'title' => null,
    'width' => 'md',
    'id' => null,
])

@php
$widthClasses = match($width) {
    'sm' => 'max-w-sm',
    'md' => 'max-w-md',
    'lg' => 'max-w-lg',
    default => 'max-w-md',
};
// "bottom" is a sheet: as tall as its content, up to 92% of the screen, scrolling by itself
$bottom = $side === 'bottom';
$panelClasses = match($side) {
    'bottom' => 'inset-x-0 bottom-0 flex max-h-[92dvh] flex-col rounded-t-[20px]',
    'left' => 'inset-y-0 left-0 w-full border-l border-border '.$widthClasses,
    default => 'inset-y-0 right-0 w-full border-l border-border '.$widthClasses,
};
$enterStart = match($side) {
    'bottom' => 'translate-y-full',
    'left' => '-translate-x-full',
    default => 'translate-x-full',
};
$enterEnd = $bottom ? 'translate-y-0' : 'translate-x-0';
@endphp

<div
    x-data="{ open: false }"
    x-on:open-{{ $name }}.window="open = true"
    x-on:close-{{ $name }}.window="open = false"
    @keydown.escape.window="open = false"
    {{ $attributes }}
>
    {{-- Backdrop --}}
    <div
        x-show="open"
        x-transition.opacity.duration.200ms
        class="fixed inset-0 z-[var(--z-modal-backdrop)] bg-surface-overlay"
        @click="open = false"
        aria-hidden="true"
        x-cloak
    ></div>

    {{-- Panel --}}
    <div
        x-show="open"
        x-transition:enter="duration-300 ease-out"
        x-transition:enter-start="{{ $enterStart }}"
        x-transition:enter-end="{{ $enterEnd }}"
        x-transition:leave="duration-200 ease-in"
        x-transition:leave-start="{{ $enterEnd }}"
        x-transition:leave-end="{{ $enterStart }}"
        x-trap.inert.noscroll="open"
        @if($id) id="{{ $id }}" @endif
        class="fixed {{ $panelClasses }} z-[var(--z-modal)] bg-surface-raised text-text-primary shadow-xl"
        role="dialog"
        aria-modal="true"
        @if($title) aria-label="{{ $title }}" @endif
        x-cloak
    >
        <div class="flex flex-col {{ $bottom ? 'min-h-0 flex-1' : 'h-full' }}">
            @if($title)
                <div @class(['flex items-center justify-between gap-3 shrink-0', 'border-b border-border px-6 py-3' => ! $bottom, 'px-4 pt-2 pb-1' => $bottom])>
                    <h2 class="text-lg font-semibold text-text-primary">{{ $title }}</h2>
                    <button
                        type="button"
                        @click="open = false"
                        class="-mr-2 flex h-11 w-11 shrink-0 cursor-pointer items-center justify-center rounded-lg text-text-muted hover:text-text-primary hover:bg-surface-sunken"
                        aria-label="{{ __('services.show.close_dialog') }}"
                    >
                        <x-heroicon-m-x-mark class="h-5 w-5" aria-hidden="true" />
                    </button>
                </div>
            @endif

            <div @class(['flex-1 overflow-y-auto overscroll-contain', 'p-6' => ! $bottom, 'min-h-0 px-4 pt-1 pb-[calc(1.25rem+env(safe-area-inset-bottom,0px))]' => $bottom])>
                {{ $slot }}
            </div>
        </div>
    </div>
</div>
