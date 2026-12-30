{{--
    Card of one branch (content grid, type "locations"). Every field is optional and leaves no empty box behind.

    The twelve rows (photo, badge, name, state, address, e-mail, description, week, exceptions, note, gallery,
    buttons) are always printed, filled or not: in a row of equal cards they line up across neighbours
    (subgrid, resources/css/branch-card.css). A wide card groups the same rows into columns.
--}}
@props(['location', 'dark' => false, 'selected' => false, 'wide' => false])

@php
    use App\Support\Seo\LocalBusinessSchema;
    use App\Support\Seo\OpeningHoursParser;
    use App\Support\Storefront\BranchHours;
    use App\Support\Storefront\BranchRoute;
    use App\Support\Storefront\ContactDetails;
    use Illuminate\Support\Facades\Storage;
    use Illuminate\Support\Str;

    $addressLines = array_filter([
        trim(($location->street ?? '').' '.($location->building ?? '')),
        trim(($location->postal_code ?? '').' '.($location->city ?? '')),
    ], fn (string $line): bool => $line !== '');

    $branchHours = BranchHours::for($location);
    $hours = $branchHours->grouped;
    $upcoming = $branchHours->upcoming;
    $hoursHeadingId = 'location-hours-heading-'.$location->id;

    $phoneHref = ContactDetails::dialHref($location->phone);
    $emailHref = ContactDetails::mailHref($location->email);
    $routeUrl = BranchRoute::url($location);

    $gallery = collect($location->gallery ?? [])->filter(fn (mixed $path): bool => is_string($path) && $path !== '')->values();
    $galleryPreview = $gallery->take(4);
    $galleryRemaining = $gallery->count() - $galleryPreview->count();

    $hasPhoto = filled($location->photo);
    $hasHoursColumn = $hours !== [] || $upcoming !== [] || $branchHours->note !== null;
@endphp

@if($wide)
<div class="branch-wide">
@endif

<article @class([
    'branch-card relative overflow-clip rounded-2xl ring-1',
    'bg-surface-raised ring-border shadow-sm' => ! $dark,
    'branch-card--dark service-card-dark ring-white/10' => $dark,
    'branch-card--wide' => $wide,
    'branch-card--no-photo' => ! $hasPhoto,
    'branch-card--no-hours' => ! $hasHoursColumn,
])>
    @if($hasPhoto)
        <div class="branch-card__photo">
            <img src="{{ Storage::url($location->photo) }}"
                 alt="{{ __('storefront.branch.photo', ['branch' => $location->name]) }}"
                 class="absolute inset-0 h-full w-full object-cover"
                 loading="lazy">
            @if($selected)
                <p class="absolute left-3 top-3 inline-flex items-center gap-1 rounded-full bg-surface-raised py-1 pl-2 pr-2.5 text-[13px] font-semibold leading-none text-(--brand-ink,var(--color-brand)) shadow-md">
                    <x-heroicon-m-check class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                    {{ __('storefront.branch.yours') }}
                </p>
            @endif
        </div>
    @elseif(! $wide)
        <div></div>
    @endif

    <div class="branch-card__group branch-card__details">
        <div class="branch-card__slot">
            @if($selected && ! $hasPhoto)
                <p class="mb-2 inline-flex items-center gap-1 rounded-full bg-(--bc-tint) py-1 pl-2 pr-2.5 text-[13px] font-semibold leading-none text-(--bc-ink)">
                    <x-heroicon-m-check class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                    {{ __('storefront.branch.yours') }}
                </p>
            @endif
        </div>

        <div class="branch-card__slot flex flex-wrap items-baseline gap-x-2 gap-y-1 content-start">
            <h3 @class([
                'min-w-0 max-w-full font-bold leading-tight tracking-tight [overflow-wrap:anywhere]',
                'text-[1.1875rem]' => ! $wide,
                'text-xl @3xl:text-2xl' => $wide,
            ])>{{ $location->name }}</h3>

            @if($location->code)
                <span class="inline-flex items-center rounded-full px-2 py-0.5 text-[11px] font-medium tracking-wide text-(--bc-muted) ring-1 ring-inset ring-(--bc-line-strong)">{{ $location->code }}</span>
            @endif
        </div>

        <div class="branch-card__slot">
            @if($branchHours->state !== null)
                <p class="mt-2 flex items-center gap-2 text-[15px] font-medium leading-snug">
                    <span class="contact-dot" data-open="{{ $branchHours->open ? 'true' : 'false' }}" aria-hidden="true"></span>
                    <span class="min-w-0">{{ $branchHours->stateShort }}</span>
                </p>
            @endif
        </div>

        <div class="branch-card__slot">
            @if($addressLines !== [])
                <address class="mt-2.5 text-[15px] not-italic leading-snug text-(--bc-muted) [overflow-wrap:anywhere]">
                    @foreach($addressLines as $line)
                        <span class="block">{{ $line }}</span>
                    @endforeach
                </address>
            @endif
        </div>

        <div class="branch-card__slot">
            @if($emailHref !== null)
                <a href="{{ $emailHref }}"
                   class="mt-0.5 inline-flex min-h-11 max-w-full items-center rounded-md text-[15px] underline decoration-(--bc-line-strong) underline-offset-4 [overflow-wrap:anywhere] hover:text-(--bc-ink) hover:decoration-current active:opacity-70"
                   aria-label="{{ __('Napisz email: :email', ['email' => $location->email]) }}">{{ $location->email }}</a>
            @endif
        </div>

        <div class="branch-card__slot">
            @if($location->description)
                <p class="mt-2 text-sm leading-relaxed text-(--bc-muted) [overflow-wrap:anywhere]">{{ Str::limit($location->description, 120) }}</p>
            @endif
        </div>
    </div>

    {{-- A wide card with nothing to put there prints no column: it would open an empty track beside the photo --}}
    @if(! $wide || $hasHoursColumn)
    <div class="branch-card__group branch-card__hours">
        <div class="branch-card__slot">
            @if($hours !== [])
                <h4 id="{{ $hoursHeadingId }}" class="sr-only">{{ __('storefront.branch.hours_of', ['branch' => $location->name]) }}</h4>
                {{-- A week read as a whole has short, known labels that must not wrap; rows as typed may be long --}}
                <table @class(['branch-hours', 'branch-hours--readable' => $branchHours->readable]) aria-labelledby="{{ $hoursHeadingId }}" role="table">
                    <tbody role="rowgroup">
                        @foreach($hours as $row)
                            <tr role="row">
                                <th scope="row" role="rowheader">
                                    @if($row['short'] !== $row['label'])
                                        <span aria-hidden="true">{{ $row['short'] }}</span>
                                        <span class="sr-only">{{ $row['label'] }}</span>
                                    @else
                                        {{ $row['label'] }}
                                    @endif
                                </th>
                                <td role="cell" @class(['is-closed' => $row['closed']])>
                                    {{-- <time> only around a clear range, the tenant's text never reformatted --}}
                                    @if(OpeningHoursParser::isUnambiguousTimeRange($row['hours']))
                                        <time>{{ $row['hours'] }}</time>
                                    @else
                                        {{ $row['hours'] }}
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>

        <div class="branch-card__slot">
            <x-storefront.opening-exceptions :upcoming="$upcoming" />
        </div>

        <div class="branch-card__slot">
            @if($branchHours->note !== null)
                <p class="mt-3 whitespace-pre-line text-sm leading-relaxed text-(--bc-muted) [overflow-wrap:anywhere]">{{ $branchHours->note }}</p>
            @endif
        </div>
    </div>
    @endif

    <div class="branch-card__group branch-card__foot">
        <div class="branch-card__slot">
            @if($gallery->isNotEmpty())
                <div class="mt-4 grid max-w-xs grid-cols-4 gap-1.5" role="group" aria-label="{{ __('Zdjęcia lokalizacji :name', ['name' => $location->name]) }}">
                    @foreach($galleryPreview as $index => $image)
                        <div class="relative aspect-square overflow-hidden rounded-lg">
                            <img src="{{ Storage::url($image) }}"
                                 alt="{{ __('Zdjęcie :n z galerii lokalizacji :name', ['n' => $index + 1, 'name' => $location->name]) }}"
                                 class="h-full w-full object-cover"
                                 loading="lazy">
                            @if($loop->last && $galleryRemaining > 0)
                                {{-- White on black/60 over a white photo: 5.74:1 --}}
                                <span class="absolute inset-0 flex items-center justify-center bg-black/60 text-xs font-semibold text-white">+{{ $galleryRemaining }}</span>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif
        </div>

        <div class="branch-card__slot branch-card__actions">
            @if($phoneHref !== null || filled($location->phone) || $routeUrl !== null)
                <div class="branch-card__buttons">
                    @if($phoneHref !== null)
                        <a href="{{ $phoneHref }}"
                           class="branch-button bg-(--brand-fill,var(--color-brand)) text-(--brand-on-fill,var(--color-text-inverse)) hover:brightness-90 active:brightness-75"
                           aria-label="{{ __('storefront.branch.call_label', ['phone' => $location->phone, 'branch' => $location->name]) }}">
                            <x-heroicon-o-phone class="h-[18px] w-[18px] shrink-0" aria-hidden="true" />
                            <span class="min-w-0">{{ $location->phone }}</span>
                        </a>
                    @elseif(filled($location->phone))
                        {{-- Nothing to dial in it, still what the branch wants read --}}
                        <p class="flex min-h-11 w-full items-center text-[15px] font-medium [overflow-wrap:anywhere]">{{ $location->phone }}</p>
                    @endif

                    @if($routeUrl !== null)
                        <a href="{{ $routeUrl }}"
                           target="_blank"
                           rel="noopener noreferrer"
                           class="branch-button border border-(--bc-line-strong) hover:bg-(--bc-hover) active:bg-(--bc-line)"
                           aria-label="{{ __('storefront.branch.route_label', ['branch' => $location->name]) }}">
                            <x-heroicon-o-map class="h-[18px] w-[18px] shrink-0" aria-hidden="true" />
                            {{ __('storefront.branch.route') }}
                        </a>
                    @endif
                </div>
            @endif
        </div>
    </div>

    <script type="application/ld+json">{!! LocalBusinessSchema::json($location) !!}</script>
</article>

@if($wide)
</div>
@endif
