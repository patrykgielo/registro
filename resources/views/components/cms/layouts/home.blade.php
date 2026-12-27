{{--
    Homepage Layout: Special Full-Control Layout

    Use for: Homepage only, custom marketing pages.
    No wrapper, no container - full control over sections.
    Builder blocks render edge-to-edge for maximum design flexibility.
--}}

@props([
    'model',  // Page instance (typically homepage)
])

<main id="main-content">
{{-- Full-width sections, no container: the narrow blocks bring their own --}}
@if($model->content)
    <x-cms.partials.builder-blocks :blocks="$model->content" contained />
@endif

{{-- Body content (if exists) in container --}}
@if($model->body)
    <div class="container mx-auto px-4 py-8">
        <div class="prose prose-lg max-w-none">
            {!! $model->body !!}
        </div>
    </div>
@endif
</main>
