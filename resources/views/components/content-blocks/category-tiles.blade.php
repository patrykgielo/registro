{{-- Block "Kategorie". Everything it prints comes from CategoryTilesBlock; null = nothing to show. --}}
@props(['data' => []])

@php
    $block = \App\Support\Storefront\CategoryTilesBlock::fromData($data);
@endphp

@if($block !== null)
    <x-blocks.partials.section-wrapper :data="$data" class="category-section">
        <x-blocks.partials.section-heading
            :heading="$block->heading"
            :subheading="$block->subheading"
            :heading-class="$block->tone->contrastHeadingClass().' break-words max-sm:text-[length:clamp(2rem,10vw,3rem)]'"
            :subheading-class="$block->tone->contrastSubheadingClass().' break-words'"
            :surface="$block->tone->textSurface"
        />

        <x-category-grid
            :tiles="$block->tiles"
            :layout="$block->layout"
            :columns="$block->columns"
            :style="$block->style"
            :theme="$block->tone->cardTheme"
            :surface="$block->tone->cardSurface"
            :heading-level="filled($block->heading) ? 'h3' : 'h2'"
            :show-count="$block->showCount"
            :show-price="$block->showPrice"
        />

        <x-blocks.partials.see-all
            :href="$block->catalogueUrl"
            :label="__('storefront.cms.see_catalogue')"
            :dark="$block->tone->lightText"
            :surface="$block->tone->textSurface"
        />
    </x-blocks.partials.section-wrapper>
@endif
