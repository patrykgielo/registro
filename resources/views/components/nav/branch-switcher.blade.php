{{--
    Branch dropdown of the header, used while the contact bar is off. Prints nothing below two active branches; the
    mobile drawer has its own list in nav/header.
--}}
@php
    $context = app(\App\Support\LocationContext::class);
@endphp

@if($context->selectionRequired())
    @php
        $selected = $context->selected();
    @endphp

    <x-interactive.dropdown align="left" width="64">
        <x-slot:trigger>
            <button
                type="button"
                class="flex min-h-11 cursor-pointer items-center gap-2 rounded-lg px-3 text-sm text-text-secondary transition-colors hover:text-text-primary hover:bg-surface-sunken focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand motion-reduce:transition-none"
                aria-haspopup="true"
                aria-label="{{ $selected ? __('storefront.nav.selected_branch', ['name' => $selected->name]) : __('storefront.nav.choose_branch') }}"
            >
                <x-heroicon-m-map-pin class="h-4 w-4 shrink-0 text-text-muted" aria-hidden="true" />
                <span class="max-w-[140px] truncate">{{ $selected?->name ?? __('storefront.nav.choose_branch') }}</span>
                <x-heroicon-m-chevron-up-down class="h-4 w-4 shrink-0 text-text-muted" aria-hidden="true" />
            </button>
        </x-slot:trigger>

        <div class="px-4 pt-1 pb-2 text-xs font-medium uppercase tracking-wide text-text-muted" role="presentation">
            {{ __('storefront.nav.branches') }}
        </div>
        {{-- No cap on branches per company: bounded height with its own scroll, Tab keeps the focused row in view --}}
        <div class="max-h-72 overflow-y-auto">
            @foreach($context->activeLocations() as $location)
                <form method="POST" action="{{ route('location.select') }}">
                    @csrf
                    <input type="hidden" name="location_id" value="{{ $location->id }}">
                    <input type="hidden" name="redirect_to" value="{{ url()->full() }}">
                    <button
                        type="submit"
                        class="flex w-full min-h-11 items-center justify-between gap-2 px-4 py-2.5 text-sm text-left transition-colors {{ $selected?->id === $location->id ? 'text-brand font-medium bg-brand-subtle' : 'text-text-secondary hover:text-text-primary hover:bg-surface-sunken' }}"
                        role="menuitemradio"
                        aria-checked="{{ $selected?->id === $location->id ? 'true' : 'false' }}"
                    >
                        <span class="truncate">{{ $location->name }}</span>
                        @if($selected?->id === $location->id)
                            <x-heroicon-m-check class="h-4 w-4 shrink-0" aria-hidden="true" />
                        @endif
                    </button>
                </form>
            @endforeach
        </div>
    </x-interactive.dropdown>
@endif
