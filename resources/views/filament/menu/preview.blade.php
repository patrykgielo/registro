{{--
    "Tak wygląda menu" (offer phase 2, 2.2): the result of NavigationService::compose() per location.
    Admin panel text (Polish on purpose). Colour only through Filament components, so light and dark
    mode follow the panel; the source of an entry is also written out, never colour-only.

    @var array<string, array{items: \Illuminate\Support\Collection, skipped: \Illuminate\Support\Collection}> $menus
--}}
<div data-testid="menu-preview">
    <x-filament::section
        compact
        icon="heroicon-o-eye"
        heading="Tak wygląda menu"
        description="Tak klienci zobaczą menu na stronie: strony z opcją „Pokaż w menu” razem z pozycjami z tej listy, od najmniejszej liczby w kolumnie „Kolejność”."
    >
        <div class="grid gap-6 md:grid-cols-2">
            @foreach ($menus as $title => $menu)
                <section
                    class="grid content-start gap-2"
                    aria-labelledby="menu-preview-heading-{{ $loop->index }}"
                    data-testid="menu-preview-{{ $loop->first ? 'header' : 'footer' }}"
                >
                    <h3 id="menu-preview-heading-{{ $loop->index }}" class="text-sm font-semibold text-gray-900 dark:text-white">{{ $title }}</h3>

                    @if ($menu['items']->isEmpty())
                        <p class="text-sm text-gray-600 dark:text-gray-400">Brak pozycji w tym miejscu menu.</p>
                    @else
                        <ol class="divide-y divide-gray-200 dark:divide-white/10">
                            @foreach ($menu['items'] as $item)
                                <li class="flex items-center gap-3 py-2">
                                    <span class="w-8 shrink-0 text-end text-sm tabular-nums text-gray-500 dark:text-gray-400">
                                        <span class="sr-only">Kolejność: </span>{{ $item['sort'] }}
                                    </span>
                                    <span class="min-w-0 flex-1">
                                        <span class="block text-sm font-medium text-gray-900 dark:text-white">{{ $item['label'] }}</span>
                                        <span class="block break-all text-xs text-gray-600 dark:text-gray-400">{{ $item['href'] }}</span>
                                    </span>
                                    <x-filament::badge size="sm" :color="$item['source'] === 'link' ? 'info' : 'gray'">
                                        {{ $item['source'] === 'link' ? 'Z tej listy' : 'Strona' }}
                                    </x-filament::badge>
                                </li>
                            @endforeach
                        </ol>
                    @endif

                    @foreach ($menu['skipped'] as $entry)
                        <p class="flex flex-wrap items-center gap-2 text-sm text-gray-700 dark:text-gray-300" data-testid="menu-preview-skipped">
                            <x-filament::badge size="sm" color="warning" icon="heroicon-m-exclamation-triangle">Pominięta</x-filament::badge>
                            <span>{{ $entry['label'] }} — {{ $entry['reason'] }}</span>
                        </p>
                    @endforeach
                </section>
            @endforeach
        </div>
    </x-filament::section>
</div>
