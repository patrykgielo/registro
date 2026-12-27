{{--
    Block "Produkty w zakładkach". Everything it prints comes from ProductTabsBlock; null = nothing to show.
    The markup is a titled list per category; resources/js/product-tabs.js makes tabs of it.
--}}
@props(['data' => []])

@php
    $block = \App\Support\Storefront\ProductTabsBlock::fromData($data);
@endphp

@if($block !== null)
    @php
        // Two such blocks on one page must not share aria-controls targets
        $uid = 'product-tabs-'.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(8));
        $tabbed = count($block->tabs) > 1;
        [$panelHeading, $cardHeading] = filled($block->heading) ? ['h3', 'h4'] : ['h2', 'h3'];
    @endphp

    <x-blocks.partials.section-wrapper :data="$data" class="category-section">
        <x-blocks.partials.section-heading
            :heading="$block->heading"
            :subheading="$block->subheading"
            :heading-class="$block->tone->contrastHeadingClass().' break-words max-sm:text-[length:clamp(2rem,10vw,3rem)]'"
            :subheading-class="$block->tone->contrastSubheadingClass().' break-words'"
            :surface="$block->tone->textSurface"
        />

        <div @class([
            'product-tabs',
            'product-tabs--'.$block->style->value,
            'product-tabs--dark' => $block->tone->lightText,
            'product-tabs--flush' => (bool) ($data['full_width'] ?? false),
        ]) @if($tabbed) data-product-tabs @endif>
            @if($tabbed)
                {{-- Before the panels, so they never flash; "load" comes after the module script, and if
                     that never ran the whole list shows again --}}
                <script>
                    (function (root) {
                        root.classList.add('product-tabs--pending');
                        addEventListener('load', function () { root.classList.remove('product-tabs--pending'); });
                    })(document.currentScript.parentElement);
                </script>

                <div class="product-tabs__bar" role="tablist" aria-label="{{ __('storefront.cms.tabs_label') }}">
                    @foreach($block->tabs as $tab)
                        <button type="button" role="tab" class="product-tabs__tab"
                                id="{{ $uid }}-tab-{{ $loop->index }}"
                                aria-controls="{{ $uid }}-panel-{{ $loop->index }}"
                                aria-selected="{{ $loop->first ? 'true' : 'false' }}"
                                tabindex="{{ $loop->first ? '0' : '-1' }}">{{ $tab->label }}</button>
                    @endforeach
                </div>
            @endif

            @foreach($block->tabs as $tab)
                <div class="product-tabs__panel" id="{{ $uid }}-panel-{{ $loop->index }}">
                    <{{ $panelHeading }} @class(['product-tabs__heading', $block->tone->contrastHeadingClass(), 'product-tabs__heading--surface' => $block->tone->textSurface])>{{ $tab->label }}</{{ $panelHeading }}>

                    <x-product-grid
                        mobile="slider"
                        :services="$tab->products"
                        :availability="$block->availability"
                        :style="$block->style"
                        :theme="$block->tone->cardTheme"
                        :surface="$block->tone->cardSurface"
                        :columns="4"
                        :heading-level="$cardHeading"
                    />

                    <x-blocks.partials.see-all
                        :href="$tab->url"
                        :label="__('storefront.cms.tab_see_all', ['name' => $tab->label])"
                        :dark="$block->tone->lightText"
                        :surface="$block->tone->textSurface"
                    />
                </div>
            @endforeach
        </div>
    </x-blocks.partials.section-wrapper>
@endif
