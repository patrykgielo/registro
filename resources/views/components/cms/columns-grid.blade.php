{{--
    Responsive column grid for CMS blocks (content grid, feature list, gallery).

    Mobile-first: one column on phones, two from md, N from lg — whatever the admin picked.
    The class strings below are LITERAL on purpose: Tailwind scans source files and cannot see a
    class name assembled from a variable. Do not interpolate; add a new arm instead.
    (Enforced by tests/Feature/Cms/NoDynamicGridColsInViewsTest.)

    @props
    - columns: stored value from the block ('2' | '3' | '4', int or string; anything else = 3)
    - gap: '4' | '6' | '8' (anything else = 8)
--}}
@props([
    'columns' => '3',
    'gap' => '8',
])

@php
    $columnClasses = match (\App\Support\Cms\GridColumns::normalize($columns)) {
        '2' => 'grid-cols-1 md:grid-cols-2',
        '4' => 'grid-cols-1 md:grid-cols-2 lg:grid-cols-4',
        default => 'grid-cols-1 md:grid-cols-2 lg:grid-cols-3',
    };

    $gapClass = match ((string) $gap) {
        '4' => 'gap-4',
        '6' => 'gap-6',
        default => 'gap-8',
    };
@endphp

<div {{ $attributes->class(['grid', $columnClasses, $gapClass]) }}>
    {{ $slot }}
</div>
