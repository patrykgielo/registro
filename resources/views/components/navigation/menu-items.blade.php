@props([
    'location' => 'header',
    'dark' => false,
    'variant' => null, // bar | drawer | footer; default: footer for the footer, bar otherwise
])

@inject('navigation', 'App\Services\NavigationService')

<x-navigation.tree
    :items="$navigation->getMenuTree($location)"
    :variant="$variant ?? ($location === 'footer' ? 'footer' : 'bar')"
    :dark="$dark"
/>
