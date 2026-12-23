@props([
    'variant' => 'default',
    'size' => 'md',
    'dot' => false,
    'icon' => null,
])

@php
// Status variants are a tinted pill with their own darker tokens (design-tokens.css), made for light
// surfaces.
$statusVariants = [
    'success' => 'bg-badge-success/10 text-badge-success',
    'warning' => 'bg-badge-warning/10 text-badge-warning',
    'error' => 'bg-badge-error/10 text-badge-error',
    'info' => 'bg-badge-info/10 text-badge-info',
];

$variants = [
    'default' => 'bg-surface-sunken text-text-secondary',
    'brand' => 'bg-brand-subtle text-brand',
    ...$statusVariants,
];

$sizes = [
    'sm' => 'text-xs px-2 py-0.5',
    'md' => 'text-xs px-2.5 py-1',
    'lg' => 'text-sm px-3 py-1',
];

$statusDotColors = [
    'success' => 'bg-badge-success',
    'warning' => 'bg-badge-warning',
    'error' => 'bg-badge-error',
    'info' => 'bg-badge-info',
];

$dotColors = [
    'default' => 'bg-text-muted',
    'brand' => 'bg-brand',
    ...$statusDotColors,
];
@endphp

<span {{ $attributes->class([
    'inline-flex items-center gap-1.5 rounded-full font-medium',
    $variants[$variant] ?? $variants['default'],
    $sizes[$size] ?? $sizes['md'],
]) }}>
    @if($dot)
        <span class="h-1.5 w-1.5 rounded-full {{ $dotColors[$variant] ?? $dotColors['default'] }}"></span>
    @elseif($icon)
        <x-dynamic-component :component="'heroicon-m-' . $icon" class="h-3.5 w-3.5 shrink-0" />
    @endif

    {{ $slot }}
</span>
