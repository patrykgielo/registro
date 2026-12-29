{{--
    Branches, hours and directions: one markup for the computer's panel and the phone's sheet, so no ids in here.
    Every branch is printed; "viewing" (contactBar in resources/js) only says which one is on screen.
    Source order is the sheet's reading order, the panel's two columns are placed by CSS.
--}}
@props([
    'chrome',
    'viewed',
    'sheet' => false,
])

<div @class(['contact-content', 'contact-content--sheet' => $sheet])>
    <div class="contact-side">
        @if($chrome->switcher)
            <div role="group" aria-label="{{ __('storefront.nav.branches') }}">
                @foreach($chrome->branches as $branch)
                    <button
                        type="button"
                        class="contact-branch"
                        data-branch="{{ $branch->id }}"
                        aria-pressed="{{ $branch->id === $viewed ? 'true' : 'false' }}"
                        :aria-pressed="viewing === {{ $branch->id }}"
                        @click="viewing = {{ $branch->id }}"
                    >
                        @if($branch->hours->state !== null)
                            <span class="contact-dot" data-open="{{ $branch->hours->open ? 'true' : 'false' }}" aria-hidden="true"></span>
                        @endif
                        <span class="contact-branch__name">{{ $branch->name }}</span>
                        @if($branch->selected)
                            <x-heroicon-m-check class="contact-branch__check" aria-hidden="true" />
                            <span class="sr-only">({{ __('storefront.contact_bar.selected') }})</span>
                        @endif
                        @if($branch->hours->stateShort !== null)
                            <span class="contact-branch__state">{{ $branch->hours->stateShort }}</span>
                        @endif
                    </button>
                @endforeach
            </div>
        @else
            <p class="contact-name">{{ $chrome->branches[0]->name }}</p>
        @endif
    </div>

    <div class="contact-hours">
        @foreach($chrome->branches as $branch)
            <div data-hours="{{ $branch->id }}" x-show="viewing === {{ $branch->id }}" @if($branch->id !== $viewed) style="display: none" @endif>
                {{-- In the sheet the list above already gives each branch's state --}}
                @if($branch->hours->state !== null && ! ($sheet && $chrome->switcher))
                    <p class="contact-state">
                        <span class="contact-dot" data-open="{{ $branch->hours->open ? 'true' : 'false' }}" aria-hidden="true"></span>
                        <span>{{ $branch->hours->state }}</span>
                    </p>
                @endif

                @if($branch->hours->week !== [])
                    <table class="contact-week">
                        <caption class="sr-only">{{ __('storefront.contact_bar.week', ['branch' => $branch->name]) }}</caption>
                        <tbody>
                            @foreach($branch->hours->week as $row)
                                {{-- Muted: not opening hours. A time has digits, "closed" and "no information" have none --}}
                                <tr @class(['is-today' => $row['today'], 'is-muted' => $branch->hours->readable && preg_match('/\d/', $row['hours']) !== 1])>
                                    <th scope="row">
                                        {{ $row['day'] }}@if($row['today']) ({{ __('storefront.contact_bar.today') }})@endif
                                        @if($row['reason'] !== null)
                                            <span class="contact-week__reason">{{ $row['reason'] }}</span>
                                        @endif
                                    </th>
                                    <td>{{ $row['hours'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @elseif($branch->hours->note === null && $branch->hours->soon === [])
                    <p class="contact-note">{{ __('storefront.contact_bar.no_hours') }}</p>
                @endif

                @if($branch->hours->soon !== [])
                    <div class="contact-soon">
                        <p class="contact-soon__title">{{ __('storefront.contact_bar.soon') }}</p>
                        <ul>
                            @foreach($branch->hours->soon as $day)
                                <li>
                                    <span>{{ $day['date'] }}@if($day['reason'] !== null), {{ $day['reason'] }}@endif</span>
                                    <span>{{ $day['hours'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if($branch->hours->note !== null)
                    <p class="contact-note">{{ $branch->hours->note }}</p>
                @endif
            </div>
        @endforeach
    </div>

    <div class="contact-actions">
        @foreach($chrome->branches as $branch)
            <div data-actions="{{ $branch->id }}" x-show="viewing === {{ $branch->id }}" @if($branch->id !== $viewed) style="display: none" @endif>
                @if($branch->addressLines !== [])
                    <p class="contact-address">
                        <x-heroicon-o-map-pin class="mt-0.5 h-[18px] w-[18px] shrink-0" aria-hidden="true" />
                        {{-- One block per line: "00-001 Warszawa" must not break in the middle --}}
                        <span>
                            @foreach($branch->addressLines as $line)
                                <span class="block">{{ $line }}</span>
                            @endforeach
                        </span>
                    </p>
                @endif

                @if(($sheet && $branch->phoneHref !== null) || $branch->routeUrl !== null)
                    <div class="contact-go">
                        @if($sheet && $branch->phoneHref !== null)
                            <a href="{{ $branch->phoneHref }}" class="contact-button contact-button--primary" aria-label="{{ __('storefront.contact_bar.call_label', ['phone' => $branch->phone]) }}">
                                <x-heroicon-o-phone class="h-[18px] w-[18px] shrink-0" aria-hidden="true" />
                                {{ __('storefront.dock.call') }}
                            </a>
                        @endif
                        @if($branch->routeUrl !== null)
                            <a href="{{ $branch->routeUrl }}" target="_blank" rel="noopener noreferrer" class="contact-button">
                                <x-heroicon-o-map class="h-[18px] w-[18px] shrink-0" aria-hidden="true" />
                                {{ __('storefront.contact_bar.route') }}
                                <span class="sr-only">({{ __('storefront.contact_bar.new_tab') }})</span>
                            </a>
                        @endif
                    </div>
                @endif

                @if($chrome->switcher && ! $branch->selected)
                    <form method="POST" action="{{ route('location.select') }}" class="contact-go">
                        @csrf
                        <input type="hidden" name="location_id" value="{{ $branch->id }}">
                        <input type="hidden" name="redirect_to" value="{{ url()->full() }}">
                        {{-- One filled button at a time: in the sheet that is "call" --}}
                        <button type="submit" @class(['contact-button', 'contact-button--primary' => ! $sheet])>
                            {{ __('storefront.contact_bar.choose') }}
                        </button>
                    </form>
                @endif
            </div>
        @endforeach
    </div>
</div>
