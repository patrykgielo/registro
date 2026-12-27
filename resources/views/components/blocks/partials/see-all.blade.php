{{--
    "See all" button under a content block. Renders nothing without an address. surface: its own white fill, for
    a gradient, photo or mid-tone section where bare dark text would be lost.
--}}
@props([
    'href' => null,
    'label' => null,
    'dark' => false,
    'surface' => false,
])

@if($href !== null)
    <div class="mt-12 text-center">
        <a href="{{ $href }}"
           class="{{ $dark ? 'inline-flex min-h-[44px] items-center justify-center rounded-full border border-white/40 px-8 py-3 text-base font-medium text-white transition-colors hover:bg-white/10 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white' : 'inline-flex min-h-[44px] items-center justify-center rounded-full border border-gray-300 px-8 py-3 text-base font-medium text-gray-900 transition-colors hover:bg-gray-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-gray-900' }}{{ $surface && ! $dark ? ' bg-white' : '' }}">
            {{ $label ?? __('storefront.cms.see_all') }}
        </a>
    </div>
@endif
