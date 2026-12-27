{{--
    Centred section heading of the content blocks. Renders nothing without either text.

    Keep these names here: SectionTone picks them in app/, which the asset build does not scan
    (text-gray-900 text-gray-600 text-white text-white/80).

    surface: the text on its own white card, for a background neither text colour reads on.
--}}
@props([
    'heading' => '',
    'subheading' => '',
    'headingClass' => 'text-gray-900',
    'subheadingClass' => 'text-gray-600',
    'surface' => false,
])

@if($heading || $subheading)
    <div class="text-center mb-16{{ $surface ? ' mx-auto w-fit max-w-full rounded-2xl bg-white px-4 py-4 sm:px-8 [&>:last-child]:mb-0' : '' }}">
        @if($heading)
            <h2 class="text-5xl md:text-6xl font-light tracking-tight {{ $headingClass }} mb-4"
                style="letter-spacing: -0.02em;">
                {{ $heading }}
            </h2>
        @endif

        @if($subheading)
            <p class="text-xl md:text-2xl {{ $subheadingClass }} max-w-3xl mx-auto font-light">
                {{ $subheading }}
            </p>
        @endif
    </div>
@endif
