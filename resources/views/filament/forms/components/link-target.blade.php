{{--
    Link field (offer phase 2, 2.7): one control "Dokąd prowadzi ...". Either a card that says WHERE the link
    goes ("Kategoria: Nagrzewnice olejowe", the address only as a small note) or a search box with grouped
    suggestions and a last row "Użyj własnego adresu". Admin panel text (Polish on purpose); colours come
    from the panel's own variables (resources/css/filament/admin.css, ".lt"), so light and dark mode follow it.
    Behaviour: resources/js/link-target.js. State: the pointer (this field) and the sibling address field.

    @var \App\Filament\Forms\Components\LinkTargetField $field
--}}
@php
    $summary = $field->summary();
    $statePath = $getStatePath();
    $urlPath = $field->urlStatePath();
    $inputId = $getId().'-search';
    $listId = $getId().'-list';
    $isOk = $summary === null || $summary['status'] === 'ok';
    $addressError = $errors->first($urlPath);
    $helper = $field->getAddressHelper();
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div
        class="lt"
        x-data="linkTarget({
            componentKey: @js($getKey()),
            idBase: @js($getId()),
            ref: $wire.$entangle(@js($statePath)),
            url: $wire.$entangle(@js($urlPath)),
        })"
        x-on:keydown.escape="cancel()"
    >
        @if ($summary !== null)
            <div class="lt-card {{ $isOk ? '' : 'lt-card--warn' }}" x-show="!changing" data-testid="link-target-card">
                <span class="lt-chip lt-chip--{{ $summary['chip'] === 'URL' ? 'own' : strtolower($summary['chip']) }}" aria-hidden="true">{{ $summary['chip'] }}</span>
                <div class="lt-body">
                    <p class="lt-title">{{ $summary['type_label'] }}: {{ $summary['name'] }}</p>
                    @if ($isOk)
                        @if ($summary['chip'] !== 'URL' && ($summary['meta'] !== null || $summary['path'] !== null))
                            <p class="lt-sub">{{ collect([$summary['meta'], $summary['path'] !== null ? 'adres: '.$summary['path'] : null])->filter()->implode(' · ') }}</p>
                        @endif
                    @else
                        <p class="lt-sub lt-sub--warn">
                            <x-filament::icon icon="heroicon-m-exclamation-triangle" class="lt-warn-icon" aria-hidden="true" />
                            <span>{{ \Illuminate\Support\Str::ucfirst((string) $summary['warning']) }} — {{ $field->getConsequence() }}.</span>
                        </p>
                    @endif
                </div>
                <div class="lt-actions">
                    <x-filament::button
                        type="button"
                        color="{{ $isOk ? 'gray' : 'warning' }}"
                        :outlined="! $isOk"
                        x-ref="change"
                        x-on:click="startChange()"
                    >
                        {{ $isOk ? 'Zmień' : 'Wybierz inny cel' }}
                    </x-filament::button>
                    @if ($summary['openable'])
                        <x-filament::button
                            tag="a"
                            color="gray"
                            :href="$summary['path']"
                            target="_blank"
                            rel="noopener"
                            icon="heroicon-m-arrow-top-right-on-square"
                            icon-position="after"
                        >
                            Otwórz na stronie
                        </x-filament::button>
                    @endif
                </div>
            </div>

            @if ($isOk && $summary['chip'] !== 'URL')
                <p class="lt-help" x-show="!changing">Gdy zmienisz nazwę lub adres tego celu, link sam za nim podąży.</p>
            @endif
        @endif

        <div class="lt-search" x-on:focusout="closeOnFocusOut($event)" @if ($summary !== null) x-show="changing" @endif>
            <div class="lt-search-box">
                <x-filament::input.wrapper :prefix-icon="'heroicon-m-magnifying-glass'">
                    <x-filament::input
                        type="text"
                        id="{{ $inputId }}"
                        x-ref="input"
                        x-model="term"
                        x-on:input="onInput()"
                        x-on:focus="openList()"
                        x-on:keydown.down.prevent="move(1)"
                        x-on:keydown.up.prevent="move(-1)"
                        x-on:keydown.enter.prevent="activate()"
                        autocomplete="off"
                        spellcheck="false"
                        role="combobox"
                        aria-autocomplete="list"
                        aria-haspopup="listbox"
                        aria-controls="{{ $listId }}"
                        x-bind:aria-expanded="open.toString()"
                        x-bind:aria-activedescendant="activeId()"
                        placeholder="Wpisz nazwę strony, kategorii, produktu lub promocji…"
                    />
                </x-filament::input.wrapper>

                @if ($summary !== null)
                    <button type="button" class="lt-cancel" x-on:click="cancel()">Anuluj zmianę</button>
                @endif
            </div>

            <div
                id="{{ $listId }}"
                class="lt-list"
                role="listbox"
                aria-label="Podpowiedzi celu linku"
                x-show="open"
                x-cloak
                x-on:mousedown.prevent
                x-on:click.outside="open = false"
            >
                <p class="lt-empty" x-show="loading && flat.length === 0">Szukam…</p>
                <p class="lt-empty" x-show="!loading && flat.length === 0 && term.trim() === ''">Brak podpowiedzi. Wpisz nazwę albo adres.</p>

                <template x-for="group in groups" :key="group.label">
                    <div role="group" x-bind:aria-label="group.label">
                        <p class="lt-group" x-text="group.label"></p>
                        <template x-for="item in group.items" :key="item.key">
                            <div
                                role="option"
                                class="lt-opt"
                                x-bind:id="optionId(item)"
                                x-bind:aria-selected="isActive(item).toString()"
                                x-bind:class="{ 'lt-opt--active': isActive(item) }"
                                x-on:click="choose(item)"
                                x-on:mousemove="hover(item)"
                                x-bind:title="item.path"
                            >
                                <span class="lt-chip" x-bind:class="'lt-chip--' + item.chip.toLowerCase()" aria-hidden="true" x-text="item.chip"></span>
                                <span class="lt-opt-name"><span x-text="item.name"></span><span class="lt-opt-type" x-text="' · ' + item.type_label"></span></span>
                                <span class="lt-opt-meta" x-show="item.meta" x-text="item.meta"></span>
                            </div>
                        </template>
                    </div>
                </template>

                <div
                    role="option"
                    class="lt-opt lt-opt--own"
                    x-show="term.trim() !== ''"
                    x-bind:id="ownId()"
                    x-bind:aria-selected="isActive(ownItem()).toString()"
                    x-bind:class="{ 'lt-opt--active': isActive(ownItem()) }"
                    x-on:click="choose(ownItem())"
                    x-on:mousemove="hover(ownItem())"
                >
                    <span class="lt-chip lt-chip--own" aria-hidden="true">URL</span>
                    <span class="lt-opt-name">Użyj własnego adresu „<span x-text="term.trim()"></span>”… <span class="lt-opt-type">(strona spoza serwisu, telefon, e-mail)</span></span>
                </div>
            </div>

            <p class="lt-help" x-show="!error">
                {{ $helper ?? 'Nie ma na liście? Wpisz adres i wybierz „Użyj własnego adresu”: https://…, ścieżka (/kontakt), tel:, mailto: albo #kotwica.' }}
            </p>
            <p class="lt-error" x-show="error" x-text="error" role="alert"></p>
            <p class="sr-only" role="status" aria-live="polite" x-text="status"></p>
        </div>

        @if (filled($addressError))
            <p class="lt-error" role="alert" data-testid="link-target-address-error">{{ $addressError }}</p>
        @endif
    </div>
</x-dynamic-component>
