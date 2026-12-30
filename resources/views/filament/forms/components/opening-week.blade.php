{{--
    The ordinary week (LocationForm). Styles: resources/css/filament/admin.css, ".oh". The state lives in the browser
    until "Zapisz", so a switch costs no request. Everything inside is ignored by Livewire's morphing, so whatever the
    server changes (errors, the old-entry warning after a save) has to be part of wire:key.

    @var \App\Filament\Forms\Components\OpeningWeekField $field
--}}
@php
    $statePath = $getStatePath();
    $id = $getId();
    $weekError = $errors->first($statePath);
    $unread = $field->hasUnreadEntries();
    $dayErrors = [];
    $ends = ['from' => __('opening_hours.from_of'), 'to' => __('opening_hours.to_of')];

    foreach (array_keys(\App\Support\Storefront\WeeklyHours::DAYS) as $index) {
        $dayErrors[$index] = $errors->first("{$statePath}.{$index}.open");
    }
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div
        class="oh"
        wire:ignore
        wire:key="{{ $id }}-{{ md5((int) $unread.$weekError.implode('|', $dayErrors)) }}"
        x-data="{
            state: $wire.$entangle(@js($statePath)),
            tidy(value) {
                const part = String(value ?? '').trim().match(/^(\d{1,2})(?:\s*[:.,]?\s*(\d{2}))?$/)

                return part && +part[1] < 24 && +(part[2] || 0) < 60 ? `${+part[1]}:${part[2] || '00'}` : value
            },
            toggle(index) {
                const day = this.state[index]
                day.open = ! day.open
                day.unknown = false

                if (day.open && ! day.from) {
                    const monday = this.state[0]
                    const copy = monday.open && monday.from ? monday : { from: '8:00', to: '16:00' }
                    day.from = copy.from
                    day.to = copy.to
                }
            },
            copyMonday() {
                for (let index = 1; index < 5; index++) {
                    this.state[index] = { ...this.state[0] }
                }
            },
        }"
    >
        <div class="oh-head">
            <h4 class="oh-title">{{ __('opening_hours.week') }}</h4>
            <button
                type="button"
                class="oh-link"
                x-on:click="copyMonday()"
                x-bind:disabled="state[0].unknown"
                aria-label="{{ __('opening_hours.copy_monday_label') }}"
            >
                {{ __('opening_hours.copy_monday') }}
            </button>
        </div>

        @if ($unread)
            <p class="oh-warning">{{ __('opening_hours.moved_to_note') }}</p>
        @endif

        @if (filled($weekError))
            <p class="oh-error" role="alert">{{ $weekError }}</p>
        @endif

        @foreach (\App\Support\Storefront\WeeklyHours::DAYS as $index => $english)
            @php
                $day = __('storefront.hours.days')[strtolower($english)];
                $errorId = "{$id}-error-{$index}";
                $invalid = filled($dayErrors[$index]);
            @endphp

            <div class="oh-day">
                <button
                    type="button"
                    role="switch"
                    class="oh-switch"
                    x-bind:aria-checked="state[{{ $index }}].open ? 'true' : 'false'"
                    x-on:click="toggle({{ $index }})"
                    aria-label="{{ __('opening_hours.open_on', ['name' => $day]) }}"
                ></button>
                <span class="oh-name" aria-hidden="true">{{ $day }}</span>

                <span class="oh-times" x-show="state[{{ $index }}].open">
                    @foreach ($ends as $end => $endName)
                        @if ($end === 'to')
                            <span aria-hidden="true">–</span>
                        @endif
                        <input
                            type="text"
                            inputmode="numeric"
                            autocomplete="off"
                            maxlength="5"
                            class="oh-input oh-time"
                            x-model="state[{{ $index }}].{{ $end }}"
                            x-on:change="state[{{ $index }}].{{ $end }} = tidy($event.target.value)"
                            aria-label="{{ str_replace(':name', $day, $endName) }}"
                            @if ($invalid) aria-invalid="true" aria-describedby="{{ $errorId }}" @endif
                        />
                    @endforeach
                </span>

                <span class="oh-closed" x-show="! state[{{ $index }}].open && ! state[{{ $index }}].unknown">{{ __('storefront.hours.closed') }}</span>

                <span class="oh-unknown" x-show="! state[{{ $index }}].open && state[{{ $index }}].unknown">
                    <span>{{ __('storefront.hours.no_information') }}</span>
                    <button
                        type="button"
                        class="oh-link"
                        {{-- The button disappears with the click, so focus moves to the switch of the same day. --}}
                        x-on:click="state[{{ $index }}].unknown = false; $el.closest('.oh-day').querySelector('[role=switch]').focus()"
                        aria-label="{{ __('opening_hours.mark_closed', ['name' => $day]) }}"
                    >{{ __('storefront.hours.closed') }}</button>
                </span>
            </div>

            @if ($invalid)
                <p class="oh-error" id="{{ $errorId }}">{{ $dayErrors[$index] }}</p>
            @endif
        @endforeach
    </div>
</x-dynamic-component>
