{{--
    Editor read-out for an automatic "Siatka treści" block (offer phase 1, 1.7; laid out by place in 1.11).
    ONE Blade pass renders every part of a diagnosis, as named sections that BuilderBlocks::renderedDiagnosis()
    collects (every Blade view costs the global view composer, and Filament evaluates a field's helper text
    several times per render). The section names start with `$prefix`, unique per diagnosis: inside an outer
    render (the Livewire page) the view factory is not flushed and a section that already exists keeps its FIRST
    content, so a second block on the page would otherwise show the first block's numbers.

      <prefix>-summary   sits right under "Sposób wyboru", before the criteria, and is sticky from `sm` up
                         (resources/css/filament/admin.css, ".fi-content-grid-auto"): the headline (the only live
                         region), the funnel in one line and the hints about the shop as a whole
      <prefix>-hints-<field>   the hints about ONE criteria field, shown right under that field (inside its helper
                         text, so a screen reader reads them with the field)

    All sentences come from App\Support\ContentGrid\ContentGridDiagnostics (Polish admin panel text); this view
    only lays them out. Only Filament components (callout, badge, icon) carry colour, so light and dark mode
    follow the panel - a hand-written Tailwind colour class would not exist in the panel CSS.
    Meaning is never colour-only: every level has its own icon and a screen-reader prefix.

    @var \App\Support\ContentGrid\GridDiagnosis $diagnosis
    @var string $prefix  unique per rendered diagnosis
--}}
@php
    use Illuminate\Support\HtmlString;

    $isEmpty = $diagnosis->headlineLevel === 'danger';

    $levels = [
        'danger' => ['color' => 'danger', 'icon' => 'heroicon-m-x-circle', 'label' => 'Problem'],
        'warning' => ['color' => 'warning', 'icon' => 'heroicon-m-exclamation-triangle', 'label' => 'Uwaga'],
        'info' => ['color' => 'info', 'icon' => 'heroicon-m-information-circle', 'label' => 'Informacja'],
    ];

    // The general hints first (they end up in the summary), then one list per field that has a hint.
    $lists = ['general' => $diagnosis->generalHints()];
    foreach (\App\Support\ContentGrid\GridDiagnosis::FIELDS as $field) {
        $lists[$field] = $diagnosis->hintsFor($field);
    }
@endphp

@foreach ($lists as $field => $hints)
    @if ($hints !== [])
        @section($prefix.'-hints-'.$field)
            <ul
                @class(['grid gap-2', 'mt-2 fi-cg-field-hints' => $field !== 'general'])
                role="list"
                aria-label="{{ $field === 'general' ? 'Wskazówki dotyczące danych' : 'Wskazówki do tego pola' }}"
                data-testid="{{ $field === 'general' ? 'diagnosis-hints' : 'field-hints' }}"
                @if ($field !== 'general') data-field="{{ $field }}" @endif
            >
                @foreach ($hints as $hint)
                    @php
                        $level = $levels[$hint['level']] ?? $levels['info'];
                        $message = new HtmlString('<span class="sr-only">'.e($level['label']).': </span>'.e($hint['message']));
                    @endphp

                    <li data-level="{{ $hint['level'] }}">
                        <x-filament::callout
                            :color="$level['color']"
                            :icon="$level['icon']"
                            icon-size="md"
                            :description="$message"
                        />
                    </li>
                @endforeach
            </ul>
        @endsection
    @endif
@endforeach

@section($prefix.'-summary')
    <section class="fi-content-grid-diagnosis grid gap-3" data-testid="content-grid-diagnosis">
        {{-- The headline updates while the admin types, so it is the one live region. --}}
        <div role="status" aria-live="polite" aria-atomic="true">
            <x-filament::callout
                :color="$isEmpty ? 'danger' : 'success'"
                :icon="$isEmpty ? 'heroicon-o-x-circle' : 'heroicon-o-check-circle'"
            >
                <x-slot name="heading">
                    <span data-testid="diagnosis-headline">{{ $diagnosis->headline }}</span>
                </x-slot>
            </x-filament::callout>
        </div>

        @if (count($diagnosis->funnel) > 1)
            {{-- One line (wraps only when the screen is too narrow); the lead-in sentence is the list's name. --}}
            <ol
                class="flex flex-wrap items-center gap-x-1.5 gap-y-2 text-xs"
                aria-label="Jak zawęża się lista — liczba produktów po każdym kroku"
                data-testid="diagnosis-funnel"
            >
                @foreach ($diagnosis->funnel as $step)
                    <li class="inline-flex items-center gap-1.5" @if ($step['zeroing']) data-zeroing="true" @endif>
                        @unless ($loop->first)
                            <x-filament::icon icon="heroicon-m-chevron-right" class="size-4 text-gray-400 dark:text-gray-500" aria-hidden="true" />
                        @endunless

                        <span @class([
                            'text-gray-700 dark:text-gray-300',
                            'font-[600]' => $step['zeroing'],
                        ])>{{ $step['label'] }}</span>

                        <x-filament::badge
                            size="sm"
                            :color="$step['zeroing'] ? 'danger' : 'gray'"
                            :icon="$step['zeroing'] ? 'heroicon-m-exclamation-triangle' : null"
                        >
                            <span class="tabular-nums">{{ $step['count'] }}</span>
                        </x-filament::badge>

                        @if ($step['zeroing'])
                            <span class="sr-only">— na tym kroku lista spada do zera</span>
                        @endif
                    </li>
                @endforeach
            </ol>
        @endif

        @if ($lists['general'] !== [])
            @yield($prefix.'-hints-general')
        @endif
    </section>
@endsection
