{{--
    Other hours on chosen dates (LocationForm), one line each. Same rules as opening-week.blade.php; the rows are
    drawn in the browser, so their errors travel with the data and are cleared once the rows move.

    @var \App\Filament\Forms\Components\OpeningExceptionsField $field
--}}
@php
    $statePath = $getStatePath();
    $id = $getId();
    $listError = $errors->first($statePath);
    $rowErrors = [];

    foreach ($errors->get("{$statePath}.*") as $key => $messages) {
        $rowErrors[(string) \Illuminate\Support\Str::of($key)->after($statePath.'.')->before('.')] = $messages[0];
    }

    $labels = [
        'row' => __('opening_hours.row'),
        'date' => __('opening_hours.date_of'),
        'reason' => __('opening_hours.reason_of'),
        'open' => __('opening_hours.open_on'),
        'from' => __('opening_hours.from_of'),
        'to' => __('opening_hours.to_of'),
        'remove' => __('opening_hours.remove'),
    ];
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div
        class="oh"
        wire:ignore
        wire:key="{{ $id }}-{{ md5($listError.json_encode($rowErrors)) }}"
        x-data="{
            state: $wire.$entangle(@js($statePath)),
            errors: @js((object) $rowErrors),
            labels: @js($labels),
            busy: false,
            tidy(value) {
                const part = String(value ?? '').trim().match(/^(\d{1,2})(?:\s*[:.,]?\s*(\d{2}))?$/)

                return part && +part[1] < 24 && +(part[2] || 0) < 60 ? `${+part[1]}:${part[2] || '00'}` : value
            },
            name(row, index) {
                const part = String(row.date || '').split('-')

                return part.length === 3 ? `${part[2]}.${part[1]}.${part[0]}` : this.labels.row.replace(':number', index + 1)
            },
            label(key, row, index) {
                return this.labels[key].replace(':name', this.name(row, index))
            },
            rows() {
                return Array.isArray(this.state) ? this.state : []
            },
            add() {
                this.state = [...this.rows(), { date: '', reason: '', open: false, from: '', to: '' }]
                this.$nextTick(() => [...this.$root.querySelectorAll('input[type=date]')].pop()?.focus())
            },
            remove(index) {
                this.errors = {}
                this.state = this.rows().filter((row, position) => position !== index)
                this.$nextTick(() => this.$refs.add.focus())
            },
            toggle(row) {
                row.open = ! row.open

                if (row.open && ! row.from) {
                    row.from = '8:00'
                    row.to = '14:00'
                }
            },
            async holidays() {
                this.busy = true

                try {
                    const found = await this.$wire.callSchemaComponentMethod(@js($getKey()), 'holidayRows', {
                        week: this.$wire.$get(@js($field->getWeekStatePath())),
                        dates: this.rows().map((row) => row.date),
                    })

                    this.errors = {}
                    this.state = [...this.rows(), ...(found || [])].sort((a, b) => String(a.date).localeCompare(String(b.date)))
                } finally {
                    this.busy = false
                }
            },
        }"
    >
        <div class="oh-head">
            <h4 class="oh-title">{{ __('opening_hours.exceptions') }}</h4>
            <button type="button" class="oh-link" x-on:click="holidays()" x-bind:disabled="busy">
                {{ __('opening_hours.add_holidays') }}
            </button>
        </div>

        @if (filled($listError))
            <p class="oh-error" role="alert">{{ $listError }}</p>
        @endif

        <div class="oh-list">
            <template x-for="(row, index) in rows()" :key="index">
                <div>
                    <div class="oh-date">
                        <input
                            type="date"
                            class="oh-input oh-picker"
                            x-model="row.date"
                            x-bind:aria-label="label('date', row, index)"
                            x-bind:aria-invalid="errors[index] ? 'true' : null"
                            x-bind:aria-describedby="errors[index] ? '{{ $id }}-error-' + index : null"
                        />
                        <input
                            type="text"
                            maxlength="{{ \App\Support\Storefront\OpeningHoursEditor::MAX_REASON }}"
                            class="oh-input oh-reason"
                            placeholder="{{ __('opening_hours.reason') }}"
                            x-model="row.reason"
                            x-bind:aria-label="label('reason', row, index)"
                        />
                        <span class="oh-times">
                            <button
                                type="button"
                                role="switch"
                                class="oh-switch"
                                x-bind:aria-checked="row.open ? 'true' : 'false'"
                                x-bind:aria-label="label('open', row, index)"
                                x-on:click="toggle(row)"
                            ></button>
                            <span class="oh-closed" x-show="! row.open">{{ __('storefront.hours.closed') }}</span>
                            <input
                                type="text"
                                inputmode="numeric"
                                autocomplete="off"
                                maxlength="5"
                                class="oh-input oh-time"
                                x-show="row.open"
                                x-model="row.from"
                                x-on:change="row.from = tidy($event.target.value)"
                                x-bind:aria-label="label('from', row, index)"
                                x-bind:aria-invalid="errors[index] ? 'true' : null"
                                x-bind:aria-describedby="errors[index] ? '{{ $id }}-error-' + index : null"
                            />
                            <span x-show="row.open" aria-hidden="true">–</span>
                            <input
                                type="text"
                                inputmode="numeric"
                                autocomplete="off"
                                maxlength="5"
                                class="oh-input oh-time"
                                x-show="row.open"
                                x-model="row.to"
                                x-on:change="row.to = tidy($event.target.value)"
                                x-bind:aria-label="label('to', row, index)"
                                x-bind:aria-invalid="errors[index] ? 'true' : null"
                                x-bind:aria-describedby="errors[index] ? '{{ $id }}-error-' + index : null"
                            />
                        </span>
                        <button type="button" class="oh-remove" x-on:click="remove(index)" x-bind:aria-label="label('remove', row, index)">
                            <x-filament::icon icon="heroicon-m-x-mark" class="oh-icon" aria-hidden="true" />
                        </button>
                    </div>
                    <p class="oh-error" x-show="errors[index]" x-text="errors[index]" x-bind:id="'{{ $id }}-error-' + index"></p>
                </div>
            </template>
            <p class="oh-empty" x-show="rows().length === 0">{{ __('opening_hours.no_exceptions') }}</p>
        </div>

        <button type="button" class="oh-button" x-ref="add" x-on:click="add()">{{ __('opening_hours.add_day') }}</button>
    </div>
</x-dynamic-component>
