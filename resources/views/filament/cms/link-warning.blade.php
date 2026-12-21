{{--
    Editor warning (offer phase 2, 2.5): links in this content whose target is hidden or deleted do not
    render on the website. Admin panel text (Polish on purpose); colour only through the Filament callout.
    Polish number agreement: 1 -> singular; 2-4 (not 12-14) -> plural; the rest -> genitive plural with a
    neuter singular verb ("5 linków nie wyświetli się").

    @var int $count
    @var array<int, string> $reasons
--}}
@php
    $mod10 = $count % 10;
    $mod100 = $count % 100;
    $few = $mod10 >= 2 && $mod10 <= 4 && ($mod100 < 12 || $mod100 > 14);

    [$noun, $verb, $because] = match (true) {
        $count === 1 => ['link', 'nie wyświetli się', 'prowadzi do ukrytego lub usuniętego celu'],
        $few => ['linki', 'nie wyświetlą się', 'prowadzą do ukrytych lub usuniętych celów'],
        default => ['linków', 'nie wyświetli się', 'prowadzi do ukrytych lub usuniętych celów'],
    };
@endphp

<div data-testid="link-warning" role="status">
    <x-filament::callout
        color="warning"
        icon="heroicon-o-exclamation-triangle"
        description="Otwórz blok z linkiem i wybierz inny cel albo wpisz własny adres."
    >
        <x-slot name="heading">
            {{ $count }} {{ $noun }} w tej treści {{ $verb }} na stronie — {{ $because }}
        </x-slot>

        <x-slot name="footer">
            <ul class="list-disc ps-5 text-sm">
                @foreach ($reasons as $reason)
                    <li>{{ \Illuminate\Support\Str::ucfirst($reason) }}</li>
                @endforeach
            </ul>
        </x-slot>
    </x-filament::callout>
</div>
