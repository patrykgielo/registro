{{--
    "Menu strony" editor (offer phase 2, 2.6): tabs Nagłówek / Stopka, the tree with drag handles and buttons,
    the "Dodaj do menu" panel and a live preview. Admin panel text (Polish on purpose); colours come from the
    panel's own variables (resources/css/filament/admin.css, ".me"), so light and dark mode follow it.
    Behaviour: resources/js/menu-editor.js (focus after a button, drag and drop -> applyStructure).

    @var \App\Filament\Pages\MenuEditor $this
--}}
@php
    use Illuminate\Support\Js;

    $organization = \App\Support\TenantFeature::currentTenant();
    $nodes = $this->draft[$this->tab] ?? [];
    $suggestions = $this->suggestions();
    $errorCounts = $this->errorCounts();
    $tabName = $this->tab === 'header' ? 'nagłówek' : 'stopka';
@endphp

<x-filament-panels::page>
    @if ($organization === null)
        <x-filament::callout color="warning" icon="heroicon-o-exclamation-triangle" heading="Brak kontekstu firmy" description="Menu edytuje się w panelu konkretnej firmy." />
    @else
        <div
            class="me"
            x-data="menuEditor()"
            x-on:menu-editor-focus.window="focusRow($event.detail)"
            x-on:menu-editor-focus-search.window="focusSearch()"
            x-on:beforeunload.window="warnBeforeLeaving($event)"
        >
            <p class="sr-only" role="status" aria-live="polite" data-testid="menu-announcement">{{ $this->announcement }}</p>

            @if ($this->dirty)
                <p class="me-status" role="status" data-testid="menu-dirty">
                    <x-filament::icon icon="heroicon-m-pencil-square" class="me-status-icon" aria-hidden="true" />
                    Masz niezapisane zmiany — klienci zobaczą je dopiero po „Zapisz menu”.
                </p>
            @endif

            @if ($this->stale)
                <div data-testid="menu-stale" role="alert">
                    <x-filament::callout
                        color="danger"
                        icon="heroicon-o-exclamation-triangle"
                        heading="Menu zostało zmienione, odkąd je otworzyłeś"
                        description="Ktoś zapisał menu albo zmieniono ustawienie „Pokaż w menu” przy stronie. Zapis teraz nadpisałby tamtą zmianę, więc go wstrzymaliśmy."
                    >
                        <x-slot name="footer">
                            <x-filament::button type="button" color="danger" size="sm" wire:click="reload">
                                Wczytaj aktualne menu (twoje niezapisane zmiany zostaną utracone)
                            </x-filament::button>
                        </x-slot>
                    </x-filament::callout>
                </div>
            @endif

            {{-- Preview: the same component the public site renders --}}
            <section class="me-card" aria-labelledby="menu-preview-title" data-testid="menu-preview">
                <header class="me-card-head">
                    <h2 id="menu-preview-title" class="me-card-title">Tak zobaczy to klient — {{ $tabName }}</h2>
                    <p class="me-muted">Podgląd odświeża się przy każdej zmianie, zanim zapiszesz.</p>
                </header>
                <iframe
                    class="me-frame me-frame--{{ $this->tab }}"
                    title="Podgląd menu: {{ $tabName }}"
                    sandbox=""
                    tabindex="-1"
                    style="height: {{ $this->previewHeight() }}px"
                    srcdoc="{{ $this->previewDocument() }}"
                ></iframe>
            </section>

            <div class="me-grid">
                {{-- The tree --}}
                <section class="me-card me-card--tree" aria-label="Pozycje menu">
                    <header class="me-card-head">
                        <x-filament::tabs label="Miejsce menu">
                            <x-filament::tabs.item
                                :active="$this->tab === 'header'"
                                :badge="$errorCounts['header'] ?: null"
                                badge-color="danger"
                                wire:click="setTab('header')"
                            >
                                Nagłówek
                            </x-filament::tabs.item>
                            <x-filament::tabs.item
                                :active="$this->tab === 'footer'"
                                :badge="$errorCounts['footer'] ?: null"
                                badge-color="danger"
                                wire:click="setTab('footer')"
                            >
                                Stopka
                            </x-filament::tabs.item>
                        </x-filament::tabs>
                        <p class="me-muted">Najwyżej 2 poziomy: pozycja i jej podmenu.</p>
                    </header>

                    @if ($this->tab === 'footer')
                        <p class="me-note">
                            W stopce pozycje najwyższego poziomu z podmenu to tytuły kolumn (np. „Oferta”, „Firma”), a ich podmenu to linki pod nimi — tak jak w podglądzie wyżej.
                        </p>
                    @endif

                    <div
                        class="me-tree"
                        wire:key="tree-{{ $this->tab }}-{{ $this->treeVersion }}"
                        x-init="bindSortables($el)"
                        x-on:end="onEnd($event, @js($this->tab))"
                        data-testid="menu-tree"
                    >
                        <ul
                            class="me-list"
                            x-sortable
                            x-sortable-group="menu-{{ $this->tab }}"
                            data-level="0"
                            aria-label="Pozycje menu: {{ $tabName }}"
                        >
                            @foreach ($nodes as $index => $node)
                                @include('filament.pages.menu-editor-row', ['node' => $node, 'location' => $this->tab, 'index' => $index, 'childIndex' => null, 'count' => count($nodes)])
                            @endforeach
                        </ul>

                        @if ($nodes === [])
                            <div class="me-empty" data-testid="menu-empty">
                                <p class="me-empty-title">Menu w {{ $this->tab === 'header' ? 'nagłówku' : 'stopce' }} jest puste</p>
                                <p class="me-muted">Wybierz stronę, kategorię lub produkt w panelu „Dodaj do menu” obok i kliknij „Dodaj”.</p>
                            </div>
                        @endif
                    </div>
                </section>

                {{-- Add to the menu --}}
                <aside class="me-card me-card--add" aria-labelledby="menu-add-title">
                    <div class="me-add">
                        <div>
                            <h2 id="menu-add-title" class="me-card-title">Dodaj do menu</h2>
                            <p class="me-muted">Wybierz, dokąd ma prowadzić nowa pozycja. Nazwa wpisze się sama — możesz ją potem zmienić. Pozycja trafi na koniec: {{ $this->tab === 'header' ? 'nagłówka' : 'stopki' }}.</p>
                        </div>

                        <div class="me-field">
                            <label for="menu-search" class="me-label-text">Znajdź w serwisie</label>
                            <x-filament::input.wrapper prefix-icon="heroicon-m-magnifying-glass">
                                <x-filament::input
                                    id="menu-search"
                                    type="search"
                                    x-ref="search"
                                    wire:model.live.debounce.300ms="search"
                                    placeholder="Wpisz nazwę strony, kategorii, produktu lub promocji…"
                                    autocomplete="off"
                                />
                            </x-filament::input.wrapper>
                            @if ($this->scope === 'page')
                                <p class="me-muted">
                                    Pokazuję tylko strony.
                                    <button type="button" class="me-link" wire:click="resetScope">Pokaż wszystko</button>
                                </p>
                            @endif
                        </div>

                        <div class="me-suggestions" data-testid="menu-suggestions" aria-live="polite">
                            @forelse ($suggestions as $group => $items)
                                <div role="group" aria-label="{{ $group }}">
                                    <p class="me-group">{{ $group }}</p>
                                    <ul class="me-suggest-list">
                                        @foreach ($items as $item)
                                            <li class="me-suggest">
                                                @php($chip = \App\Filament\Forms\Components\LinkTargetField::chipFor($item['type']))
                                                <span class="me-chip me-chip--{{ strtolower($chip) }}" aria-hidden="true">{{ $chip }}</span>
                                                <span class="me-suggest-name" @if ($item['path']) title="{{ $item['path'] }}" @endif>{{ $item['name'] }}@if ($item['meta']) <span class="me-muted">· {{ $item['meta'] }}</span>@endif</span>
                                                <x-filament::button
                                                    type="button"
                                                    size="sm"
                                                    color="primary"
                                                    outlined
                                                    wire:click="addTarget({{ Js::from($item['key']) }})"
                                                    aria-label="Dodaj do menu: {{ $item['name'] }}"
                                                >
                                                    Dodaj
                                                </x-filament::button>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @empty
                                <p class="me-muted" data-testid="menu-no-suggestions">
                                    @if (trim($this->search) === '')
                                        Brak podpowiedzi. Użyj skrótów poniżej.
                                    @else
                                        Nic nie znaleziono dla „{{ trim($this->search) }}”. Spróbuj innej nazwy albo dodaj własny link.
                                    @endif
                                </p>
                            @endforelse
                        </div>

                        <div class="me-shortcuts">
                            <p class="me-label-text">Szybkie skróty</p>
                            <div class="me-shortcut-row">
                                @if ($this->supportsRentals())
                                    <button type="button" class="me-pill" wire:click="addShortcut('rentals')">+ Katalog wypożyczalni</button>
                                @endif
                                @if ($this->supportsAppointments())
                                    <button type="button" class="me-pill" wire:click="addShortcut('services')">+ Katalog usług</button>
                                @endif
                                <button type="button" class="me-pill" wire:click="showPages">+ Strona…</button>
                                <button type="button" class="me-pill" wire:click="mountAction('addCustom')">+ Własny link</button>
                                <button type="button" class="me-pill" wire:click="mountAction('addHeading')">+ Nagłówek bez linku</button>
                            </div>
                            <p class="me-muted">Strony nie trafiają do menu same. Zaznaczenie „Pokaż w menu” przy stronie dodaje ją tutaj, na koniec nagłówka.</p>
                        </div>
                    </div>
                </aside>
            </div>
        </div>
    @endif
</x-filament-panels::page>
