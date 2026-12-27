{{--
    The storefront menu: ONE component for the live header, the mobile drawer, the footer and the editor
    preview (App\Support\Cms\MenuTree::preview()), so the preview cannot drift from the site.

    `items` is the resolved tree (App\Services\NavigationService::getMenuTree()): only entries that lead
    somewhere are in it. `variant`:
      bar    - header, desktop: top-level links; an entry with children is a disclosure dropdown
               (button with aria-expanded, Escape closes and returns focus, leaving the group closes it;
               works with the keyboard and on touch - it never depends on hover)
      drawer - mobile drawer: the same entries, children listed under their parent, always visible
      footer - columns (see navigation.footer-columns)
    `preview` renders the dropdowns open and without Alpine so a static page can show them.
--}}
@props([
    'items' => [],
    'variant' => 'bar',
    'dark' => false,
    'preview' => false,
])

@inject('navigation', 'App\Services\NavigationService')

@php
    $isActive = fn (?string $href): bool => ! $preview && $href !== null && $navigation->isActive($href);
    // Unique per render: two trees on one page (or a preview next to the live menu) must not share ids.
    $idPrefix = 'nav-'.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(6));
@endphp

@if($variant === 'footer')
    <x-navigation.footer-columns
        :columns="$navigation->footerColumns($items, __('storefront.footer.navigation'))"
        :preview="$preview"
    />
@else
    @if($preview)
        <nav class="flex flex-wrap items-center gap-8 pb-40" aria-label="{{ __('storefront.nav.menu_label') }}">
    @endif

    @foreach($items as $item)
        @php
            $children = $item['children'];
            $childActive = collect($children)->contains(fn ($child) => $isActive($child['href']));
        @endphp

        @if($children === [])
            <x-ios.nav-item
                :href="$item['href']"
                :label="$item['label']"
                :active="$isActive($item['href'])"
                :dark="$dark"
            />
        @elseif($variant === 'drawer')
            <div class="space-y-1">
                @if($item['href'] !== null)
                    <x-ios.nav-item
                        :href="$item['href']"
                        :label="$item['label']"
                        :active="$isActive($item['href'])"
                        :dark="$dark"
                    />
                @else
                    <p class="px-4 pt-3 pb-1 text-xs font-semibold uppercase tracking-wider text-gray-500">{{ $item['label'] }}</p>
                @endif
                <div class="ml-4 space-y-1 border-l border-gray-200 pl-2">
                    @foreach($children as $child)
                        <x-ios.nav-item
                            :href="$child['href']"
                            :label="$child['label']"
                            :active="$isActive($child['href'])"
                            :dark="$dark"
                        />
                    @endforeach
                </div>
            </div>
        @else
            @php
                $panelId = $idPrefix.'-submenu-'.$loop->index;
                $parentActive = $isActive($item['href']) || $childActive;
                $toggleColor = $parentActive
                    ? ($dark ? 'text-[#0AB1EA] font-semibold' : 'text-cyan-500 font-semibold')
                    : ($dark ? 'text-white hover:text-[#0AB1EA]' : 'text-gray-700 hover:text-cyan-500');
            @endphp
            <div
                class="relative flex items-center"
                x-data="{ open: {{ $preview ? 'true' : 'false' }} }"
                @keydown.escape="if (open) { open = false; $refs.toggle.focus() }"
                @click.outside="open = false"
                @focusout="if (! $el.contains($event.relatedTarget)) open = false"
            >
                @if($item['href'] !== null)
                    <x-ios.nav-item
                        :href="$item['href']"
                        :label="$item['label']"
                        :active="$parentActive"
                        :dark="$dark"
                    />
                    <button
                        type="button"
                        x-ref="toggle"
                        @click="open = !open"
                        :aria-expanded="open.toString()"
                        aria-expanded="{{ $preview ? 'true' : 'false' }}"
                        aria-controls="{{ $panelId }}"
                        aria-label="{{ __('storefront.nav.submenu_toggle', ['label' => $item['label']]) }}"
                        class="-ml-2 hidden min-h-[44px] min-w-[32px] items-center justify-center rounded-md transition-colors duration-200 md:inline-flex {{ $toggleColor }}"
                    >
                        <x-heroicon-m-chevron-down class="h-4 w-4 transition-transform" ::class="open && 'rotate-180'" aria-hidden="true" />
                    </button>
                @else
                    <button
                        type="button"
                        x-ref="toggle"
                        @click="open = !open"
                        :aria-expanded="open.toString()"
                        aria-expanded="{{ $preview ? 'true' : 'false' }}"
                        aria-controls="{{ $panelId }}"
                        class="hidden items-center gap-1 px-3 py-2 transition-colors duration-200 md:inline-flex {{ $toggleColor }}"
                    >
                        <span>{{ $item['label'] }}</span>
                        <x-heroicon-m-chevron-down class="h-4 w-4 transition-transform" ::class="open && 'rotate-180'" aria-hidden="true" />
                    </button>
                @endif

                <div
                    id="{{ $panelId }}"
                    @unless($preview) x-show="open" x-cloak x-transition.opacity.duration.150ms @endunless
                    class="absolute left-0 top-full z-[var(--z-dropdown)] mt-1 min-w-[14rem] rounded-lg border border-border bg-surface-raised py-1 shadow-lg"
                >
                    <ul class="space-y-0.5">
                        @foreach($children as $child)
                            <li>
                                <a
                                    href="{{ $child['href'] }}"
                                    class="block px-4 py-2 text-sm text-text-primary transition-colors hover:bg-surface-sunken {{ $isActive($child['href']) ? 'font-semibold text-cyan-600' : '' }}"
                                    @if($isActive($child['href'])) aria-current="page" @endif
                                >{{ $child['label'] }}</a>
                            </li>
                        @endforeach
                    </ul>
                </div>
            </div>
        @endif
    @endforeach

    @if($preview)
        </nav>
    @endif
@endif
