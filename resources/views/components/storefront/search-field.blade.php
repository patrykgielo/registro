{{--
    Labelled search input with a clear link, for a plain GET form. The submit button belongs to the form.

    Props: name, id, label, value, placeholder, clearUrl (address without the search; the link shows only
    when there is a value). Extra classes go on the wrapper.
--}}
@props([
    'name' => 'q',
    'id',
    'label',
    'value' => null,
    'placeholder' => null,
    'clearUrl' => null,
])

@php $clearable = $clearUrl !== null && filled($value); @endphp

<div {{ $attributes->class(['min-w-0 space-y-1.5']) }}>
    <label for="{{ $id }}" class="block text-sm font-medium text-text-primary">{{ $label }}</label>

    <div class="relative">
        <div class="pointer-events-none absolute inset-y-0 left-0 flex items-center pl-3">
            <x-heroicon-m-magnifying-glass class="h-4 w-4 text-text-muted" aria-hidden="true" />
        </div>

        {{-- text-base: a smaller input makes iOS zoom the page on focus --}}
        <input
            type="search"
            name="{{ $name }}"
            id="{{ $id }}"
            value="{{ $value }}"
            maxlength="80"
            enterkeyhint="search"
            autocomplete="off"
            @if($placeholder !== null) placeholder="{{ $placeholder }}" @endif
            @class([
                'block h-11 w-full rounded-lg border border-border bg-surface-raised py-2.5 pl-9 text-base text-text-primary placeholder:text-text-muted',
                'transition-colors duration-200 ease-out hover:border-border-strong focus:border-(--brand-ink,var(--color-brand)) focus:outline-none focus:ring-2 focus:ring-brand/20',
                'pr-11 [&::-webkit-search-cancel-button]:appearance-none' => $clearable,
                'pr-3' => ! $clearable,
            ])
        >

        @if($clearable)
            <a href="{{ $clearUrl }}" class="absolute right-0 top-1/2 flex h-11 w-11 -translate-y-1/2 items-center justify-center rounded-lg text-text-muted hover:text-text-primary">
                <x-heroicon-m-x-mark class="h-5 w-5" aria-hidden="true" />
                <span class="sr-only">{{ __('rentals.index.search_clear') }}</span>
            </a>
        @endif
    </div>
</div>
