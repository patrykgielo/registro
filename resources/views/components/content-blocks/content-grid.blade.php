@props(['data' => []])

@php
    use App\Support\Cms\LinkTarget;
    use App\Support\ContentGridResolver;
    use App\Support\Rental\TileAvailability;

    $contentType = $data['content_type'] ?? 'services';
    $heading = $data['heading'] ?? '';
    $subheading = $data['subheading'] ?? '';

    // Text colour, tile theme and surface follow the section background; old background keys are translated.
    $tone = \App\Support\Cms\SectionTone::forBlock($data);
    $data = $tone->data;
    $isDark = $tone->isDark;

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

    // Product tiles: style (block, then site setting); theme and surface come from the tone.
    $cardStyle = $contentType === 'services' ? \App\Support\Storefront\ProductGridStyle::forBlock($data) : null;
@endphp

{{-- Nothing visible to render (every picked item deactivated / unpublished / deleted, or none picked):
     render nothing — a heading over an empty grid, or a warning box, is worse than no block. --}}
@if($items->isNotEmpty())
<x-blocks.partials.section-wrapper :data="$data">
    <x-blocks.partials.section-heading
        :heading="$heading"
        :subheading="$subheading"
        :heading-class="$tone->headingClass"
        :subheading-class="$tone->subheadingClass"
    />

    @if($contentType === 'services')
        <x-product-grid
            :services="$items"
            :availability="$tileAvailability"
            :style="$cardStyle"
            :theme="$tone->cardTheme"
            :columns="$data['columns'] ?? null"
            :surface="$tone->cardSurface"
        />
    @elseif($contentType === 'locations')
        {{-- A branch has no page of its own: its own card, not x-cms.card --}}
        @php
            $ownBranch = app(\App\Support\LocationContext::class)->highlightedId();
        @endphp

        @if($items->count() === 1)
            <div class="not-prose">
                <x-ios.location-card :location="$items->first()" :dark="$isDark" :selected="$items->first()->id === $ownBranch" wide />
            </div>
        @else
            @php
                $withPhoto = $items->filter(fn ($branch) => filled($branch->photo))->count();
                // Rows line up across cards, unless only some have a photo: those keep their natural heights
                $aligned = $withPhoto === 0 || $withPhoto === $items->count();
                $branchColumns = $items->count() === 2 ? '2' : \App\Support\Cms\GridColumns::normalize($data['columns'] ?? null);
                $branchGrid = \Illuminate\Support\Arr::toCssClasses([
                    'not-prose',
                    'branch-grid--two' => $branchColumns === '2',
                    'branch-grid--three' => $branchColumns === '3',
                    'branch-grid--four' => $branchColumns === '4',
                    'branch-grid--aligned' => $aligned,
                    'items-start' => ! $aligned,
                ]);
            @endphp
            <div class="branch-list">
                <x-cms.columns-grid :columns="$branchColumns" gap="6" :class="$branchGrid">
                    @foreach($items as $item)
                        <x-ios.location-card :location="$item" :dark="$isDark" :selected="$item->id === $ownBranch" />
                    @endforeach
                </x-cms.columns-grid>
            </div>
        @endif
    @else
        <x-cms.columns-grid :columns="$data['columns'] ?? null" gap="8">
            @foreach($items as $item)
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
            @endforeach
        </x-cms.columns-grid>
    @endif

    <x-blocks.partials.see-all :href="$seeAllHref" :label="$queryCriteria->seeAllLabel ?? null" :dark="$isDark" />
</x-blocks.partials.section-wrapper>
@endif
