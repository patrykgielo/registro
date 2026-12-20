@props([
    'location' => 'header',
    'dark' => false,
])

@inject('navigation', 'App\Services\NavigationService')

@foreach($navigation->getMenuItems($location) as $item)
    <x-ios.nav-item
        :href="$item['href']"
        :label="$item['label']"
        :active="$navigation->isActive($item['href'])"
        :dark="$dark"
    />
@endforeach
