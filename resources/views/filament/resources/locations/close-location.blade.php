<x-filament-panels::page>
    {{-- Styles: resources/css/filament/admin.css, ".close-branch". --}}
    <div class="close-branch" x-data
        x-on:close-branch-focus.window="setTimeout(() => document.getElementById($event.detail.id)?.focus(), 350)">

        @if ($closed)
            <x-filament::callout color="gray" icon="heroicon-o-lock-closed"
                :heading="'Oddział '.$branch->name.' jest zamknięty'"
                description="Nie widać go na stronie ani w codziennej pracy. Stare zamówienia nadal go pokazują." />

            <div class="close-branch-controls">
                {{ $this->reopenAction }}
                <x-filament::button tag="a" color="gray" :href="$listUrl">Wróć do listy lokalizacji</x-filament::button>
            </div>
        @elseif ($blocker)
            <x-filament::callout color="warning" icon="heroicon-o-exclamation-triangle" :description="$blocker" />

            @if ($pointsToList)
                <div class="close-branch-controls">
                    <x-filament::button tag="a" color="gray" :href="$listUrl">Przejdź do listy: „Ustaw jako główną”</x-filament::button>
                </div>
            @endif
        @else
            @if ($branch->is_active)
                <x-filament::section>
                    <div class="close-branch-row">
                        <div class="close-branch-name">
                            <strong>Zacznij od wstrzymania nowych zamówień</strong>
                            <small>Klienci przestaną widzieć ten oddział przy nowych zamówieniach. Przyjęte zamówienia działają normalnie.</small>
                        </div>
                        {{ $this->pauseAction }}
                    </div>
                </x-filament::section>
            @elseif ($decides)
                <x-filament::callout color="success" icon="heroicon-o-check-circle"
                    heading="Wszystkie zamówienia są zakończone"
                    :description="$products !== [] && ! $ready ? 'Zdecyduj, co ze sprzętem.' : ($decidedAny ? 'O całym sprzęcie już zdecydowano.' : 'W tym oddziale nie ma sprzętu.')" />
            @else
                <x-filament::callout color="success" icon="heroicon-o-pause-circle"
                    heading="Nowe zamówienia są wstrzymane"
                    description="Klienci nie mogą wybrać tego oddziału. Przyjęte zamówienia działają normalnie." />
            @endif

            @if ($matters->any())
                <x-filament::callout color="warning" icon="heroicon-o-clock"
                    :heading="$matters->describe()"
                    description="Sprzęt przeniesiesz dopiero po zakończeniu wszystkich.">
                    <x-slot name="footer">
                        <div class="close-branch-controls">
                            @if ($matters->orders)
                                <x-filament::button tag="a" color="gray" :href="\App\Filament\Resources\OrderResource::unfinishedOrdersUrl($branch)">
                                    Pokaż zamówienia
                                </x-filament::button>
                            @endif
                            @if ($matters->rentals)
                                <x-filament::button tag="a" color="gray" :href="\App\Filament\Resources\RentalResource::unfinishedRentalsUrl($branch)">
                                    Pokaż wypożyczenia
                                </x-filament::button>
                            @endif
                        </div>
                    </x-slot>
                </x-filament::callout>
            @endif

            @if ($matters->ordersWithoutBranch)
                <p class="close-branch-note">Zamówienia bez przypisanego oddziału w całej firmie: {{ $matters->ordersWithoutBranch }}. Nie blokują zamknięcia.</p>
            @endif

            @if ($decides && $products !== [])
                <x-filament::section>
                    @if (! $ready && $branches)
                        <div class="close-branch-row" wire:key="move-all">
                            <label class="close-branch-name" for="move-all-target"><strong>Przenieś wszystko do:</strong></label>
                            <div class="close-branch-controls">
                                <x-filament::input.wrapper>
                                    <x-filament::input.select id="move-all-target" wire:model="moveAllTarget">
                                        <option value="">Wybierz</option>
                                        @foreach ($branches as $id => $name)
                                            <option value="{{ $id }}">{{ $name }}</option>
                                        @endforeach
                                    </x-filament::input.select>
                                </x-filament::input.wrapper>
                                {{ $this->moveAllAction }}
                            </div>
                        </div>
                    @endif

                    @foreach ($products as $product)
                        <div class="close-branch-row" wire:key="product-{{ $product['id'] }}">
                            <div class="close-branch-name">
                                <strong>{{ $product['name'] }}</strong>
                                <small>{{ $product['detail'] }}</small>
                            </div>
                            <div class="close-branch-controls">
                                @if ($product['outcome'] === null)
                                    <x-filament::input.wrapper>
                                        <x-filament::input.select id="close-branch-target-{{ $product['id'] }}"
                                            wire:model="targets.{{ $product['id'] }}" aria-label="Co zrobić: {{ $product['name'] }}">
                                            <option value="">Wybierz</option>
                                            @foreach ($branches as $id => $name)
                                                <option value="{{ $id }}">{{ $name }}</option>
                                            @endforeach
                                            <option value="{{ $withdraw }}">Wycofaj z firmy</option>
                                        </x-filament::input.select>
                                    </x-filament::input.wrapper>
                                    {{ ($this->decideAction)(['service' => $product['id']]) }}
                                @else
                                    <span class="close-branch-outcome">{{ $product['outcome'] }}</span>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </x-filament::section>
            @endif
        @endif

        @if (! $closed && ! $branch->is_active)
            <p class="close-branch-note">Aby znów przyjmować zamówienia, włącz „Aktywna” w <x-filament::link :href="$editUrl">edycji oddziału</x-filament::link>.</p>
        @endif

        @if (! $closed && ! $branch->isPrimary())
            <div class="close-branch-row close-branch-footer">
                <div class="close-branch-name" role="status">{{ $reason }}</div>
                @if ($ready)
                    {{ $this->closeAction }}
                @else
                    <x-filament::button color="danger" disabled>Zamknij oddział</x-filament::button>
                @endif
            </div>
        @endif
    </div>
</x-filament-panels::page>
