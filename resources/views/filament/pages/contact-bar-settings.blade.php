<x-filament-panels::page>
    {{-- Inline styles and this block: the storefront stylesheet is not loaded in the panel. --}}
    <style>
        .contact-bar-settings { display: grid; grid-template-columns: minmax(0, 1fr); gap: 1.5rem; align-items: start; }

        @media (min-width: 64rem) {
            .contact-bar-settings { grid-template-columns: 24rem minmax(0, 1fr); }
            /* Below the panel's 4rem top bar. */
            .contact-bar-preview { position: sticky; top: 5rem; }
        }
    </style>

    @php
        $preview = $this->getPreview();
        $colours = $preview['colours'];
        $barStyle = $colours->cssVariables().' display: flex; align-items: center; gap: 1rem; height: 2.75rem; padding: 0 1rem; white-space: nowrap; overflow: hidden; font-size: 0.875rem; background: var(--bar-bg); color: var(--bar-text);';
        $dot = $preview['open']
            ? 'background: var(--bar-dot-open); border: 2px solid var(--bar-dot-open);'
            : ($colours->tintedDots
                ? 'background: var(--bar-dot-closed); border: 2px solid var(--bar-dot-closed);'
                : 'background: transparent; border: 2px solid var(--bar-dot-closed);');
        $dot .= ' display: inline-block; flex: none; width: 0.625rem; height: 0.625rem; border-radius: 9999px;';
        // The order and weights of components/nav/contact-bar. Only the branch name gives way, never the state.
        $trigger = 'display: flex; align-items: center; gap: 0.5rem; min-width: 0;';
        $name = 'overflow: hidden; text-overflow: ellipsis; min-width: 0; font-weight: 600;';
        $state = 'flex: none; font-weight: 400;';
        $end = 'display: flex; align-items: center; gap: 0.5rem; min-width: 0; margin-left: auto; color: var(--bar-muted);';
        $separator = 'flex: none; width: 1px; height: 1.125rem; margin: 0 0.375rem; background: var(--bar-muted); opacity: 0.4;';
        $icon = 'flex: none; width: 1.125rem; height: 1.125rem;';
        $frame = 'overflow: hidden; border: 1px solid #d5dae1; border-radius: 0.75rem; background: #ffffff; color: #14171c;';
        $header = 'display: flex; align-items: center; justify-content: space-between; height: 3.5rem; padding: 0 1rem; border-bottom: 1px solid #e5e7eb; font-size: 0.875rem; font-weight: 600;';
        $button = 'display: flex; flex: 1; align-items: center; justify-content: center; height: 3rem; border-radius: 0.75rem; font-weight: 500;';
        $note = 'margin-bottom: 0.75rem;';
    @endphp

    <div class="contact-bar-settings">
        <form wire:submit="save">
            {{ $this->form }}

            <div style="margin-top: 1.5rem;">
                <x-filament::button type="submit" wire:loading.attr="disabled" wire:target="save">
                    Zapisz
                </x-filament::button>
            </div>
        </form>

        <div class="contact-bar-preview" style="min-width: 0;">
            <x-filament::section heading="Podgląd">
                @if($preview['sample'])
                    <p style="{{ $note }} font-weight: 600;">Przykładowe dane: firma nie ma jeszcze telefonu, godzin ani adresu.</p>
                @endif

                @unless($preview['enabled'])
                    <p style="{{ $note }} font-weight: 600;">Pasek jest wyłączony: wybór oddziału wraca do nagłówka.</p>
                @endunless

                @if($preview['colourMissing'])
                    <p style="{{ $note }}">Wybierz własny kolor. Do tego czasu pasek jest ciemny.</p>
                @endif

                <p style="margin-bottom: 0.5rem; font-size: 0.875rem;">Na komputerze</p>

                {{-- A narrow column scrolls the drawing instead of cutting it. --}}
                <div style="overflow-x: auto;">
                    <div style="{{ $frame }} min-width: 30rem;">
                        @if($preview['enabled'])
                            <div data-preview="computer" style="{{ $barStyle }}">
                                @if($preview['button'])
                                    <span style="{{ $trigger }}">
                                        <x-heroicon-o-map-pin style="{{ $icon }}" aria-hidden="true" />
                                        <span style="{{ $name }}">{{ $preview['name'] }}</span>
                                        @if($preview['state'] !== null)
                                            <span style="{{ $separator }}" aria-hidden="true"></span>
                                            <span style="{{ $dot }}" aria-hidden="true"></span>
                                            <span style="{{ $state }}">{{ $preview['state'] }}</span>
                                        @endif
                                        <span aria-hidden="true">▾</span>
                                    </span>
                                @elseif($preview['address'] !== null)
                                    <span style="{{ $trigger }} color: var(--bar-muted);">
                                        <x-heroicon-o-map-pin style="{{ $icon }}" aria-hidden="true" />
                                        <span style="{{ $name }} font-weight: 400;">{{ $preview['address'] }}</span>
                                    </span>
                                @endif
                                @if($preview['phone'] !== null)
                                    <span style="display: flex; align-items: center; gap: 0.5rem; margin-left: auto; flex: none; font-weight: 700;">
                                        <x-heroicon-o-phone style="{{ $icon }}" aria-hidden="true" />
                                        <span>{{ $preview['phone'] }}</span>
                                    </span>
                                @endif
                            </div>
                        @endif
                        <div style="{{ $header }}"><span>Logo</span><span style="font-weight: 400;">Menu strony</span></div>
                        <div style="height: 4rem;"></div>
                    </div>
                </div>

                <p style="margin: 1.5rem 0 0.5rem; font-size: 0.875rem;">Na telefonie</p>

                <div style="overflow-x: auto;">
                    <div style="{{ $frame }} max-width: 22rem; min-width: 20rem;">
                        @if($preview['enabled'] && $preview['button'])
                            <div data-preview="phone" style="{{ $barStyle }}">
                                <span style="{{ $trigger }} width: 100%;">
                                    @if($preview['stateShort'] !== null)
                                        <span style="{{ $dot }}" aria-hidden="true"></span>
                                        <span style="{{ $state }}">{{ $preview['stateShort'] }}</span>
                                        <span style="{{ $end }}">
                                            <span style="{{ $name }} font-weight: 400;">{{ $preview['name'] }}</span>
                                            <span aria-hidden="true">▾</span>
                                        </span>
                                    @else
                                        <x-heroicon-o-map-pin style="{{ $icon }}" aria-hidden="true" />
                                        <span style="{{ $name }}">{{ $preview['name'] }}</span>
                                        <span style="{{ $end }}"><span aria-hidden="true">▾</span></span>
                                    @endif
                                </span>
                            </div>
                        @endif
                        <div style="{{ $header }}"><span>Logo</span><span style="font-weight: 400;">☰</span></div>
                        <div style="height: 6rem;"></div>
                        @if($preview['phoneButtons'] && ($preview['canCall'] || $preview['canAsk']))
                            <div data-preview="buttons" style="display: flex; gap: 0.75rem; padding: 0.75rem 1rem; border-top: 1px solid #e5e7eb;">
                                @if($preview['canCall'])
                                    <span style="{{ $button }} border: 1px solid #9ca3af;">{{ __('storefront.dock.call') }}</span>
                                @endif
                                @if($preview['canAsk'])
                                    <span style="{{ $button }} background: {{ $preview['brandButton']['fill'] }}; color: {{ $preview['brandButton']['onFill'] }};">{{ __('storefront.dock.ask') }}</span>
                                @endif
                            </div>
                        @endif
                    </div>
                </div>

                @if($preview['enabled'] && ! $preview['button'])
                    <p style="margin-top: 0.5rem; font-size: 0.875rem;">Na telefonie pasek się nie pokaże: nie ma oddziału z godzinami ani adresem.</p>
                @endif
                @unless($preview['phoneButtons'])
                    <p style="margin-top: 0.5rem; font-size: 0.875rem;">Przyciski na telefonie są wyłączone.</p>
                @endunless

                <p style="margin-top: 1rem; font-size: 0.875rem;">
                    Telefon i godziny edytujesz przy oddziale:
                    <x-filament::link :href="$preview['locationsUrl']">Lokalizacje</x-filament::link>.
                </p>
            </x-filament::section>
        </div>
    </div>
</x-filament-panels::page>
