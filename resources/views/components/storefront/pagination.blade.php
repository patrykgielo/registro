@props(['paginator'])

@if($paginator->hasPages())
    {{-- The default view draws the current and disabled items shorter than the 44px links, and narrow numbers under 44px wide --}}
    <div class="mt-10 [&_[aria-current]>span]:min-h-11 [&_[aria-disabled]>span]:min-h-11 [&_nav>div:first-child>span]:min-h-11 [&_nav_a]:min-w-11 [&_nav_a]:justify-center [&_[aria-current]>span]:min-w-11 [&_[aria-current]>span]:justify-center">
        {{ $paginator->links() }}
    </div>
@endif
