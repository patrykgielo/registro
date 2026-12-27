{{-- The section library inside the slide-over of SectionBuilder. A card calls the mounted action with its key;
     the server checks the key against what this editor offers. Search and group jumps are client-side
     (resources/js/section-library.js). --}}
<div class="sb-lib" x-data="sectionLibrary">
    <div class="sb-lib__tools">
        <label class="sb-lib__label" for="sb-lib-search">Szukaj sekcji</label>
        <div class="sb-lib__search">
            <input class="sb-lib__input" id="sb-lib-search" type="search" x-ref="search" x-model="query"
                   placeholder="np. kategorie, produkty, zdjęcie" autocomplete="off" x-on:keydown.enter.prevent>
            <button class="sb-lib__button" type="button" x-cloak x-show="query !== ''" x-on:click="reset">Wyczyść</button>
        </div>
        <nav class="sb-lib__jump" aria-label="Grupy sekcji" x-show="query.trim() === ''">
            @foreach ($groups as ['group' => $group])
                <button type="button" x-on:click="jump(@js($group->value))">{{ $group->chip() }}</button>
            @endforeach
        </nav>
        <p class="fi-sr-only" role="status" aria-live="polite" x-text="query.trim() === '' ? '' : 'Znaleziono: ' + total"></p>
    </div>

    <div class="sb-lib__body" x-ref="body">
        @foreach ($groups as ['group' => $group, 'presets' => $presets])
            <section class="sb-lib__group" data-group="{{ $group->value }}" aria-labelledby="sb-group-{{ $group->value }}"
                     x-show="hasMatch(@js(array_map(fn ($preset) => $preset->searchText(), $presets)))">
                <h3 id="sb-group-{{ $group->value }}">{{ $group->label() }}</h3>
                <ul class="sb-lib__cards">
                    @foreach ($presets as $preset)
                        <li x-show="matches(@js($preset->searchText()))">
                            <button class="sb-card" type="button" data-card="{{ $preset->key }}" data-search="{{ $preset->searchText() }}"
                                    wire:click="callMountedAction({ preset: @js($preset->key) })"
                                    wire:loading.attr="disabled" wire:target="callMountedAction">
                                <span class="sb-card__picture"><img alt="" src="{{ $preset->pictureSrc() }}"></span>
                                <span class="sb-card__text">
                                    <span class="sb-card__name">{{ $preset->label }}</span>
                                    <span class="sb-card__desc">{{ $preset->description }}</span>
                                    @if ($preset->superAdminOnly)
                                        <span class="sb-chip sb-chip--info">Widzi tylko super-admin</span>
                                    @endif
                                </span>
                            </button>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach

        <div class="sb-lib__empty" x-cloak x-show="total === 0">
            <p>Nie ma sekcji pasującej do „<span x-text="query.trim()"></span>”.<br>Spróbuj: „kategorie”, „zdjęcie” albo „przycisk”.</p>
            <button class="sb-lib__button" type="button" x-on:click="reset">Pokaż wszystkie sekcje</button>
        </div>
    </div>
</div>
