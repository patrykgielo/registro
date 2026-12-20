{{--
    Editor read-out for an automatic "Siatka treści" block (offer phase 1, 1.7).
    All sentences come from App\Support\ContentGrid\ContentGridDiagnostics (Polish admin panel text);
    this view only lays them out. Only Filament components (callout, badge, icon) carry colour, so light
    and dark mode follow the panel - a hand-written Tailwind colour class would not exist in the panel CSS.

    Hierarchy: headline (live region) -> funnel (where the list shrinks) -> hints (what to fix).
    Meaning is never colour-only: every level has its own icon and a screen-reader prefix.

    @var \App\Support\ContentGrid\GridDiagnosis $diagnosis
--}}
@php
    use Illuminate\Support\HtmlString;

    $isEmpty = $diagnosis->headlineLevel === 'danger';

    $levels = [
        'danger' => ['color' => 'danger', 'icon' => 'heroicon-m-x-circle', 'label' => 'Problem'],
        'warning' => ['color' => 'warning', 'icon' => 'heroicon-m-exclamation-triangle', 'label' => 'Uwaga'],
        'info' => ['color' => 'info', 'icon' => 'heroicon-m-information-circle', 'label' => 'Informacja'],
    ];
@endphp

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
        <div class="grid gap-1.5">
            <p class="text-xs text-gray-600 dark:text-gray-400">Jak zawęża się lista — liczba produktów po każdym kroku</p>

            <ol class="flex flex-wrap items-center gap-x-1.5 gap-y-2 text-xs" data-testid="diagnosis-funnel">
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
        </div>
    @endif

    @if ($diagnosis->hints !== [])
        <ul class="grid gap-2" role="list" aria-label="Wskazówki dotyczące danych" data-testid="diagnosis-hints">
            @foreach ($diagnosis->hints as $hint)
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
    @endif
</section>
