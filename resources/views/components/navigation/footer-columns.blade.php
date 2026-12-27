{{--
    The footer menu as columns: a top-level entry with children is a column (its label is the title, the
    children are the links); links without children share one column. Used by the live footer and, through
    components/navigation/tree.blade.php, by the editor preview.
    `columns` comes from NavigationService::footerColumns().
--}}
@props([
    'columns' => [],
    'preview' => false,
])

@inject('navigation', 'App\Services\NavigationService')

@php
    $columnCount = count($columns);
    $gridClass = match (true) {
        $columnCount >= 3 => 'sm:grid-cols-2 lg:grid-cols-3',
        $columnCount === 2 => 'sm:grid-cols-2',
        default => '',
    };
    $isActive = fn (?string $href): bool => ! $preview && $href !== null && $navigation->isActive($href);
@endphp

@if($columnCount > 0)
    <div class="grid grid-cols-1 gap-8 {{ $gridClass }} {{ $preview ? 'rounded-lg bg-dark-bg p-6 text-dark-text' : '' }}">
        @foreach($columns as $index => $column)
            <nav aria-labelledby="footer-nav-{{ $index }}">
                <h4 id="footer-nav-{{ $index }}" class="mb-4 text-sm font-semibold uppercase tracking-wider text-dark-text-muted">
                    @if($column['href'] !== null)
                        <a
                            href="{{ $column['href'] }}"
                            class="transition-colors hover:text-dark-text"
                            @if($isActive($column['href'])) aria-current="page" @endif
                        >{{ $column['title'] }}</a>
                    @else
                        {{ $column['title'] }}
                    @endif
                </h4>
                <ul class="space-y-3 text-sm">
                    @foreach($column['links'] as $link)
                        <li>
                            <a
                                href="{{ $link['href'] }}"
                                class="text-dark-text-muted transition-colors hover:text-dark-text {{ $isActive($link['href']) ? 'font-semibold text-dark-text' : '' }}"
                                @if($isActive($link['href'])) aria-current="page" @endif
                            >{{ $link['label'] }}</a>
                        </li>
                    @endforeach
                </ul>
            </nav>
        @endforeach
    </div>
@endif
