@props(['data' => []])

@php
    use Illuminate\Support\Facades\Storage;

    $features = $data['features'] ?? [];
    $layout = $data['layout'] ?? 'grid';
    $image = $data['image'] ?? null;
    $heading = $data['heading'] ?? '';
    $subheading = $data['subheading'] ?? '';

    // Translates the old background_color keys; this block keeps its own text colours.
    $data = \App\Support\Cms\SectionTone::forBlock($data)->data;
@endphp

<x-blocks.partials.section-wrapper :data="$data">
    <x-blocks.partials.section-heading :heading="$heading" :subheading="$subheading" />

        @if(empty($features))
            <div class="max-w-2xl mx-auto bg-yellow-50 border border-yellow-200 rounded-2xl p-6">
                <div class="flex items-start gap-3">
                    <x-heroicon-s-exclamation-triangle class="w-6 h-6 text-yellow-600 flex-shrink-0" />
                    <div>
                        <p class="font-bold text-yellow-900">{{ __('storefront.cms.no_features') }}</p>
                        <p class="mt-1 text-yellow-800">{{ __('storefront.cms.add_features') }}</p>
                    </div>
                </div>
            </div>
        @else
            @if($layout === 'split')
                {{-- Split layout with image --}}
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-12 items-center">
                    @if($image)
                        <div>
                            <img src="{{ Storage::url($image) }}"
                                 alt="{{ $heading }}"
                                 class="w-full rounded-2xl shadow-2xl">
                        </div>
                    @endif

                    <div class="space-y-8">
                        @foreach($features as $feature)
                            <div class="flex gap-4">
                                <div class="flex-shrink-0">
                                    <div class="w-12 h-12 bg-primary-100 rounded-xl flex items-center justify-center">
                                        <x-dynamic-component :component="\App\Support\Heroicons::component(strtolower($feature['icon'] ?? 'star'))" class="w-6 h-6 text-primary-600" />
                                    </div>
                                </div>
                                <div>
                                    <h3 class="text-xl font-bold text-gray-900 mb-2">{{ $feature['title'] ?? '' }}</h3>
                                    <p class="text-gray-600">{{ $feature['description'] ?? '' }}</p>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            @else
                {{-- Grid layout --}}
                <x-cms.columns-grid :columns="$data['columns'] ?? null" gap="8">
                    @foreach($features as $feature)
                        <div class="text-center">
                            <div class="w-16 h-16 bg-primary-100 rounded-2xl flex items-center justify-center mx-auto mb-4">
                                <x-dynamic-component :component="\App\Support\Heroicons::component(strtolower($feature['icon'] ?? 'star'))" class="w-8 h-8 text-primary-600" />
                            </div>
                            <h3 class="text-xl font-bold text-gray-900 mb-2">{{ $feature['title'] ?? '' }}</h3>
                            <p class="text-gray-600">{{ $feature['description'] ?? '' }}</p>
                        </div>
                    @endforeach
                </x-cms.columns-grid>
            @endif
        @endif
</x-blocks.partials.section-wrapper>
