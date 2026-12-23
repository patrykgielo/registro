@props(['data' => []])

@php
    use App\Support\Cms\LinkTarget;
    use App\Support\ContentGridResolver;
    use App\Support\Rental\TileAvailability;

    $contentType = $data['content_type'] ?? 'services';
    $heading = $data['heading'] ?? '';
    $subheading = $data['subheading'] ?? '';

    // Backwards compatibility: old background_color was a string key
    $backgroundType = $data['background_type'] ?? null;
    if (!$backgroundType && isset($data['background_color'])) {
        $oldBgColor = $data['background_color'];
        if (in_array($oldBgColor, ['white', 'neutral-50', 'primary-50', 'dark'])) {
            $data['background_type'] = 'solid';
            $data['background_color'] = match($oldBgColor) {
                'neutral-50' => '#f9fafb',
                'primary-50' => '#f0f9ff',
                'dark' => '#1f2937',
                default => '#ffffff',
            };
        } else {
            // Services default to dark theme
            $defaultBg = $contentType === 'services' ? 'dark' : 'white';
            $backgroundColor = $data['background_color'] ?? $defaultBg;
            if ($backgroundColor === 'dark') {
                $data['background_type'] = 'solid';
                $data['background_color'] = '#1f2937';
            }
        }
    }

    // Manual picks (content_items) or automatic criteria (mode=query) - one entry point, one visibility gate
    $items = ContentGridResolver::resolve($contentType, $data);
    $queryCriteria = ContentGridResolver::queryCriteria($contentType, $data);

    // Stock badge per tile: ONE bulk call for the whole grid (a tile renders once per card, so a
    // query inside it would be an N+1). Same numbers as the catalogue and the product page.
    // "See all" link: a stored pointer wins over the stored address; an unreachable target hides the link.
    $seeAllHref = ($queryCriteria?->seeAllUrl !== null || $queryCriteria?->seeAllRef !== null)
        ? app(\App\Support\Cms\LinkResolver::class)->hrefFor($queryCriteria->seeAllUrl, $queryCriteria->seeAllRef?->toArray())
        : null;

    $tileAvailability = $contentType === 'services' ? app(TileAvailability::class)->for($items) : [];

    // Detect if background is dark (luminance calculation per WCAG)
    $isColorDark = function (string $hex): bool {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }
        $r = hexdec(substr($hex, 0, 2));
        $g = hexdec(substr($hex, 2, 2));
        $b = hexdec(substr($hex, 4, 2));
        $luminance = (0.299 * $r + 0.587 * $g + 0.114 * $b) / 255;
        return $luminance < 0.5;
    };

    $isDark = ($data['background_type'] ?? 'none') === 'solid'
        && isset($data['background_color'])
        && $isColorDark($data['background_color']);

    // WCAG relative luminance, null for anything but a hex colour.
    $relativeLuminance = function (string $hex): ?float {
        if (preg_match('/^#?([0-9a-f]{3}|[0-9a-f]{6})$/i', $hex, $match) !== 1) {
            return null;
        }
        $hex = strlen($match[1]) === 3 ? preg_replace('/./', '$0$0', $match[1]) : $match[1];
        [$r, $g, $b] = array_map(function (string $channel): float {
            $value = hexdec($channel) / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, str_split($hex, 2));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    };

    // Product tiles: style (block, then site setting) and colour theme (block, then section background).
    if ($contentType === 'services') {
        $cardStyle = \App\Support\Storefront\ProductGridStyle::forBlock($data);
        $cardTheme = \App\Support\Storefront\ProductGridStyle::themeForBlock($data, $isDark);
        // The frameless catalogue style writes straight on the section. Its faintest text (#626871 light,
        // #9da4ae dark; brand ink is stronger) reaches 4.5:1 only on a background of relative luminance
        // >= 0.8 resp. <= 0.042. Otherwise, and on a gradient or a photo, it gets its own surface.
        $sectionLuminance = match ($data['background_type'] ?? 'none') {
            'solid' => $relativeLuminance((string) ($data['background_color'] ?? '#ffffff')),
            'gradient', 'image' => null,
            default => 1.0,
        };
        $cardSurface = $sectionLuminance === null
            || ($cardTheme === 'dark' ? $sectionLuminance > 0.042 : $sectionLuminance < 0.8);
    }

    // Text classes based on dark variant
    $headingClasses = $isDark ? 'text-white' : 'text-gray-900';
    $subheadingClasses = $isDark ? 'text-white/80' : 'text-gray-600';
@endphp

{{-- Nothing visible to render (every picked item deactivated / unpublished / deleted, or none picked):
     render nothing — a heading over an empty grid, or a warning box, is worse than no block. --}}
@if($items->isNotEmpty())
<x-blocks.partials.section-wrapper :data="$data">
    @if($heading || $subheading)
        <div class="text-center mb-16">
            @if($heading)
                <h2 class="text-5xl md:text-6xl font-light tracking-tight {{ $headingClasses }} mb-4"
                    style="letter-spacing: -0.02em;">
                    {{ $heading }}
                </h2>
            @endif

            @if($subheading)
                <p class="text-xl md:text-2xl {{ $subheadingClasses }} max-w-3xl mx-auto font-light">
                    {{ $subheading }}
                </p>
            @endif
        </div>
    @endif

    @if($contentType === 'services')
        <x-product-grid
            :services="$items"
            :availability="$tileAvailability"
            :style="$cardStyle"
            :theme="$cardTheme"
            :columns="$data['columns'] ?? null"
            :surface="$cardSurface"
        />
    @else
        <x-cms.columns-grid :columns="$data['columns'] ?? null" gap="8">
            @foreach($items as $item)
                @if($contentType === 'locations')
                    {{-- Has no detail route (out of Faza 1 scope) — own card, not x-cms.card --}}
                    <x-ios.location-card :location="$item" :dark="$isDark" />
                @else
                    {{-- CMS Content Card for posts, promotions, portfolio --}}
                    @php
                        $itemUrl = ($item->slug ?? false) ? route(match($contentType) {
                            'posts' => 'post.show',
                            'promotions' => 'promotion.show',
                            'portfolio' => 'portfolio.show',
                            default => 'home'
                        }, $item->slug) : '#';
                    @endphp
                    <x-cms.card :item="$item" :url="$itemUrl" :dark="$isDark" />
                @endif
            @endforeach
        </x-cms.columns-grid>
    @endif

    @if($seeAllHref !== null)
        <div class="mt-12 text-center">
            <a href="{{ $seeAllHref }}"
               class="{{ $isDark ? 'inline-flex min-h-[44px] items-center justify-center rounded-full border border-white/40 px-8 py-3 text-base font-medium text-white transition-colors hover:bg-white/10 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white' : 'inline-flex min-h-[44px] items-center justify-center rounded-full border border-gray-300 px-8 py-3 text-base font-medium text-gray-900 transition-colors hover:bg-gray-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-gray-900' }}">
                {{ $queryCriteria->seeAllLabel ?? __('storefront.cms.see_all') }}
            </a>
        </div>
    @endif
</x-blocks.partials.section-wrapper>
@endif
