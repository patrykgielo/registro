{{--
    The next date exceptions of a branch, on the branch card and on the inquiry form's contact card, so both say the
    same thing the same way. Rows come from BranchHours::$upcoming; styles in resources/css/branch-card.css.
--}}
@props(['upcoming' => []])

@if($upcoming !== [])
    <table {{ $attributes->class(['branch-exceptions']) }} role="table">
        <caption class="sr-only">{{ __('storefront.branch.exceptions') }}</caption>
        <tbody role="rowgroup">
            @foreach($upcoming as $day)
                <tr role="row">
                    <th scope="row" role="rowheader">
                        @if($day['reason'] !== null)
                            {{ $day['reason'] }}
                            <span class="branch-exceptions__date">{{ $day['date'] }}</span>
                        @else
                            <span class="branch-exceptions__day">{{ $day['date'] }}</span>
                        @endif
                    </th>
                    <td role="cell" @class(['is-closed' => $day['closed']])>
                        @if(\App\Support\Seo\OpeningHoursParser::isUnambiguousTimeRange($day['hours']))
                            <time>{{ $day['hours'] }}</time>
                        @else
                            {{ $day['hours'] }}
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
@endif
