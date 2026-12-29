{{--
    Contact bar above the header. One line of a fixed height (--contact-bar-height in app.css): on phones the sticky
    wrapper's negative offset equals it, so nothing here may wrap. One button opens the hours of every branch: a panel
    under it from md, a bottom sheet on phones.

    Colours are the company's setting and reach the bar only as the --bar-* variables on its root. The panel and the
    sheet keep the light surface whatever the bar colour is.
--}}
@props([
    'chrome',
])

@php
    $colours = \App\Support\Storefront\ContactBarColours::current();

    // Hover and open state must not cost contrast. Very dark and very light bars have room to move towards the text;
    // the mid tones of a brand or custom colour move away from it.
    $lightness = array_sum(sscanf($colours->background, '#%02x%02x%02x'));
    $room = $colours->tintedDots || $lightness < 96 || $lightness > 672;
    $hover = match (true) {
        $room && $lightness > 384 => 'var(--bar-text) 7%',
        $room => 'var(--bar-text) 14%',
        $colours->text === '#ffffff' => '#000000 22%',
        default => '#ffffff 40%',
    };

    $branches = $chrome->branches;
    // A company's only branch stands in when none is marked as the main one
    $shown = $chrome->branch ?? ($chrome->switcher ? null : ($branches[0] ?? null));
    $viewed = $shown ?? ($branches[0] ?? null);
    $hasPanel = $viewed !== null && ($chrome->switcher || $viewed->hasPanel);
    $name = $shown?->name ?? __('storefront.nav.choose_branch');
    $hours = $shown?->hours;
@endphp

<div
    role="region"
    aria-label="{{ __('storefront.contact_bar.label') }}"
    style="{{ $colours->cssVariables() }} --bar-hover: color-mix(in oklab, var(--bar-bg), {{ $hover }});"
    x-data="contactBar({{ $viewed?->id ?? 'null' }})"
    @class([
        'site-contact-bar relative z-10 h-(--contact-bar-height) bg-(--bar-bg) text-sm max-[360px]:text-[13px] text-(--bar-text)',
        'max-md:hidden' => ! $chrome->showBarOnPhone,
    ])
>
    <x-layout.container class="flex h-full items-center gap-4">
        @if($hasPanel)
            <div
                class="relative -ml-3 hidden h-full min-w-0 md:block"
                @click.outside="close()"
                @focusout="leave($event)"
                @keydown.escape.window="close()"
            >
                <button
                    type="button"
                    x-ref="trigger"
                    data-bar-control
                    class="contact-trigger"
                    aria-expanded="false"
                    :aria-expanded="open"
                    aria-controls="contact-pop"
                    @click="open = ! open"
                >
                    <x-heroicon-o-map-pin class="h-[18px] w-[18px] shrink-0" aria-hidden="true" />
                    <span class="contact-trigger__name max-w-[18rem]">{{ $name }}</span>
                    @if($hours?->state !== null)
                        <span class="contact-trigger__separator" aria-hidden="true"></span>
                        <span class="contact-dot" data-open="{{ $hours->open ? 'true' : 'false' }}" aria-hidden="true"></span>
                        <span class="shrink-0">{{ $hours->state }}</span>
                    @endif
                    <x-heroicon-m-chevron-down class="contact-trigger__chevron" aria-hidden="true" />
                </button>

                <div
                    id="contact-pop"
                    x-ref="pop"
                    x-show="open"
                    x-cloak
                    x-transition.opacity.duration.150ms
                    role="group"
                    aria-label="{{ __('storefront.contact_bar.panel_title') }}"
                    @class(['contact-panel contact-pop', 'contact-pop--one' => ! $chrome->switcher])
                >
                    <x-nav.contact-panel :chrome="$chrome" :viewed="$viewed->id" />
                </div>
            </div>

            {{-- Phones: the whole bar is the button. Only the branch name may be cut off. --}}
            <button
                type="button"
                data-bar-control
                class="contact-trigger contact-trigger--phone -mx-4 px-4 sm:-mx-6 sm:px-6 md:hidden"
                aria-haspopup="dialog"
                aria-controls="contact-sheet"
                aria-expanded="false"
                :aria-expanded="sheet"
                @click="openSheet($el)"
            >
                @if($hours?->state !== null)
                    <span class="contact-dot" data-open="{{ $hours->open ? 'true' : 'false' }}" aria-hidden="true"></span>
                    <span class="shrink-0">{{ $hours->stateShort }}</span>
                    <span class="contact-trigger__end">
                        <span class="truncate">{{ $name }}</span>
                        <x-heroicon-m-chevron-down class="contact-trigger__chevron" aria-hidden="true" />
                    </span>
                @else
                    <x-heroicon-o-map-pin class="h-[18px] w-[18px] shrink-0" aria-hidden="true" />
                    <span class="contact-trigger__name">{{ $name }}</span>
                    <span class="contact-trigger__end">
                        <x-heroicon-m-chevron-down class="contact-trigger__chevron" aria-hidden="true" />
                    </span>
                @endif
                <span class="sr-only">, {{ __('storefront.contact_bar.show_hours') }}</span>
            </button>
        @elseif($chrome->companyAddress !== null)
            <p class="flex min-w-0 items-center gap-2 text-(--bar-muted)">
                <x-heroicon-o-map-pin class="h-[18px] w-[18px] shrink-0" aria-hidden="true" />
                <span class="truncate">{{ $chrome->companyAddress }}</span>
            </p>
        @endif

        @if($chrome->phoneHref !== null)
            <a
                href="{{ $chrome->phoneHref }}"
                data-bar-control
                class="ml-auto hidden h-full shrink-0 items-center gap-2 rounded-md text-base font-bold tracking-tight text-(--bar-text) underline-offset-4 hover:underline md:inline-flex"
                aria-label="{{ __('storefront.contact_bar.call_label', ['phone' => $chrome->phone]) }}"
            >
                <x-heroicon-o-phone class="h-[18px] w-[18px] shrink-0" aria-hidden="true" />
                <span class="max-w-[16rem] truncate">{{ $chrome->phone }}</span>
            </a>
        @endif
    </x-layout.container>

    @if($hasPanel)
        {{-- Outside the sticky wrapper's stacking context, or the contact dock would paint over the sheet --}}
        <template x-teleport="body">
            <x-interactive.drawer
                name="contact-sheet"
                side="bottom"
                id="contact-sheet"
                :title="__('storefront.contact_bar.panel_title')"
                class="contact-panel md:hidden"
            >
                {{-- The button's aria-expanded follows the drawer's own state --}}
                <span hidden x-effect="sheet = open"></span>
                <x-nav.contact-panel :chrome="$chrome" :viewed="$viewed->id" sheet />
            </x-interactive.drawer>
        </template>
    @endif
</div>
