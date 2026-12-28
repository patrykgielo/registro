{{--
    Builder Blocks Renderer

    THE renderer of Builder blocks: every page layout and the portfolio page use it. A new block type gets
    its branch here (and its place in App\Filament\Sections\SectionEditor).

    Stored content is untrusted: an entry without a type or data, of an unknown type, or without its main
    value prints nothing - no wrapper either - instead of breaking the page.

    @props
    - blocks: array of builder blocks
    - fullWidth: boolean (for full-width layout)
    - minimal: boolean (for minimal layout)
    - contained: boolean, the page has no container (home layout): the narrow blocks get their own
    - portfolio: boolean, the portfolio page keeps its own colours of the quote and the framed button
--}}

@props([
    'blocks',
    'fullWidth' => false,
    'minimal' => false,
    'contained' => false,
    'portfolio' => false,
])

@php
    // The other blocks are full-width sections with a container of their own.
    $narrowTypes = ['image', 'gallery', 'video', 'quote', 'cta', 'two_columns', 'three_columns'];
    $sectionSettings = ['background_type', 'background_color', 'background_image', 'gradient_from', 'gradient_to', 'gradient_direction', 'overlay_color', 'overlay_opacity', 'css_id', 'css_classes'];
@endphp

@php app(\App\Support\Cms\LinkResolver::class)->warmBlocks($blocks); @endphp

@foreach($blocks as $block)
    @continue(! is_array($block) || ! is_string($block['type'] ?? null) || ! is_array($block['data'] ?? null))
    @php
        // A list where a single value is expected would be a 500. The narrow blocks hold nothing else
        // (besides the gallery's files and the link pointers); of the others only the section settings.
        $narrow = in_array($block['type'], $narrowTypes, true);
        $block['data'] = array_filter($block['data'], fn (mixed $value, int|string $key): bool => is_scalar($value)
            || ($narrow ? $key === 'images' || str_ends_with((string) $key, '_ref') : ! in_array($key, $sectionSettings, true)), ARRAY_FILTER_USE_BOTH);

        // Rendered first: a block that prints nothing must not leave a wrapper behind.
        ob_start();
    @endphp
    @if($block['type'] === 'image' && filled($block['data']['image'] ?? null) && is_string($block['data']['image']))
        @php $size = $block['data']['size'] ?? null; @endphp
        <div class="mb-8 @if($size === 'full') w-full @elseif($size === 'large') max-w-3xl mx-auto @elseif($size === 'medium') max-w-2xl mx-auto @else max-w-xl mx-auto @endif">
            <img src="{{ Storage::url($block['data']['image']) }}"
                 alt="{{ $block['data']['alt'] ?? '' }}"
                 class="w-full rounded-lg">
            @if(!empty($block['data']['caption']))
                <p class="text-sm text-gray-600 text-center mt-2">{{ $block['data']['caption'] }}</p>
            @endif
        </div>

    @elseif($block['type'] === 'gallery' && ($images = array_filter((array) ($block['data']['images'] ?? []), fn (mixed $file): bool => is_string($file) && $file !== '')) !== [])
        <div class="mb-8">
            <x-cms.columns-grid :columns="$block['data']['columns'] ?? null" gap="4">
                @foreach($images as $image)
                    <img src="{{ Storage::url($image) }}"
                         alt=""
                         class="w-full h-64 object-cover rounded-lg">
                @endforeach
            </x-cms.columns-grid>
        </div>

    {{-- http(s) only: any other scheme in an iframe source can run script on this page --}}
    @elseif($block['type'] === 'video' && is_string($block['data']['url'] ?? null) && preg_match('#^\s*https?://#i', $block['data']['url']))
        <div class="mb-8">
            <div class="aspect-w-16 aspect-h-9">
                <iframe src="{{ $block['data']['url'] }}"
                        frameborder="0"
                        allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture"
                        allowfullscreen
                        class="w-full h-96 rounded-lg"></iframe>
            </div>
            @if(!empty($block['data']['caption']))
                <p class="text-sm text-gray-600 text-center mt-2">{{ $block['data']['caption'] }}</p>
            @endif
        </div>

    @elseif($block['type'] === 'cta' && is_string($block['data']['heading'] ?? null))
        @php $style = $block['data']['style'] ?? null; @endphp
        <div class="mb-8 p-8 rounded-lg @if($style === 'primary') {{ $portfolio ? 'bg-blue-50' : 'bg-primary-50' }} @elseif($style === 'accent') bg-green-50 @else bg-gray-50 @endif">
            <h3 class="text-2xl font-bold mb-4">{{ $block['data']['heading'] }}</h3>
            @if(!empty($block['data']['description']))
                <p class="text-gray-700 mb-6">{{ $block['data']['description'] }}</p>
            @endif
            @if(!empty($block['data']['button_url']) && ($ctaHref = app(\App\Support\Cms\LinkResolver::class)->href($block['data'], 'button_url')) !== null)
                <a href="{{ $ctaHref }}"
                   class="inline-block @if($portfolio) px-6 py-3 rounded-lg font-semibold @if($style === 'primary') bg-blue-600 text-white hover:bg-blue-700 @elseif($style === 'accent') bg-green-600 text-white hover:bg-green-700 @else bg-gray-600 text-white hover:bg-gray-700 @endif
                          @else min-h-11 px-6 py-3 rounded-lg font-semibold transition-colors focus:outline-none focus:ring-2 focus:ring-offset-2
                          @if($style === 'primary') bg-primary-500 text-white hover:bg-primary-600 focus:ring-primary-400
                          @elseif($style === 'accent') bg-green-600 text-white hover:bg-green-700 focus:ring-green-400
                          @else bg-gray-600 text-white hover:bg-gray-700 focus:ring-gray-400 @endif @endif">
                    {{ $block['data']['button_text'] ?? __('services.show.learn_more') }}
                </a>
            @endif
        </div>

    @elseif($block['type'] === 'two_columns' && (filled($block['data']['left_column'] ?? null) || filled($block['data']['right_column'] ?? null)))
        <div class="mb-8 grid grid-cols-1 md:grid-cols-2 gap-8">
            <div class="prose prose-registro max-w-none">{!! $block['data']['left_column'] ?? '' !!}</div>
            <div class="prose prose-registro max-w-none">{!! $block['data']['right_column'] ?? '' !!}</div>
        </div>

    @elseif($block['type'] === 'three_columns' && (filled($block['data']['column_1'] ?? null) || filled($block['data']['column_2'] ?? null) || filled($block['data']['column_3'] ?? null)))
        <div class="mb-8 grid grid-cols-1 md:grid-cols-3 gap-6">
            <div class="prose prose-registro max-w-none">{!! $block['data']['column_1'] ?? '' !!}</div>
            <div class="prose prose-registro max-w-none">{!! $block['data']['column_2'] ?? '' !!}</div>
            <div class="prose prose-registro max-w-none">{!! $block['data']['column_3'] ?? '' !!}</div>
        </div>

    @elseif($block['type'] === 'quote' && filled($block['data']['quote'] ?? null))
        <blockquote class="mb-8 border-l-4 {{ $portfolio ? 'border-purple-600' : 'border-primary-400' }} pl-6 py-4 {{ $portfolio ? 'bg-purple-50' : 'bg-gray-50' }} rounded-r-lg">
            <p class="text-xl text-gray-700 italic mb-4">{{ $block['data']['quote'] }}</p>
            @if(!empty($block['data']['author']))
                <footer class="text-gray-600">
                    <strong>{{ $block['data']['author'] }}</strong>
                    @if(!empty($block['data']['author_title']))
                        <span class="text-gray-500"> - {{ $block['data']['author_title'] }}</span>
                    @endif
                </footer>
            @endif
        </blockquote>

    {{-- Advanced blocks (use existing components) --}}
    @elseif($block['type'] === 'hero')
        <x-content-blocks.hero :data="$block['data']" />

    @elseif($block['type'] === 'content_grid')
        <x-content-blocks.content-grid :data="$block['data']" />

    @elseif($block['type'] === 'category_tiles')
        <x-content-blocks.category-tiles :data="$block['data']" />

    @elseif($block['type'] === 'product_tabs')
        <x-content-blocks.product-tabs :data="$block['data']" />

    @elseif($block['type'] === 'inquiry_form')
        <x-content-blocks.inquiry-form :data="$block['data']" />

    @elseif($block['type'] === 'feature_list')
        <x-content-blocks.feature-list :data="$block['data']" />

    @elseif($block['type'] === 'cta_banner')
        <x-content-blocks.cta-banner :data="$block['data']" />

    @elseif($block['type'] === 'text_block')
        <x-content-blocks.text-block :data="$block['data']" />

    @elseif($block['type'] === 'custom_html')
        <x-content-blocks.custom-html :data="$block['data']" />
    @endif
    @php $html = trim((string) ob_get_clean()); @endphp
    @if($html !== '')
    <div data-track-section="{{ $block['type'] }}-{{ $loop->index }}"
         data-track-block="{{ $block['type'] }}"
         data-track-position="{{ $loop->index }}">
    @if($contained && $narrow)
    <div class="container mx-auto px-4 pt-8">
        {!! $html !!}
    </div>
    @else
        {!! $html !!}
    @endif
    </div>
    @endif
@endforeach
