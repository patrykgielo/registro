<?php

declare(strict_types=1);

namespace App\Support\Storefront;

use App\Models\Location;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Everything the storefront says about one branch's hours, at one moment in the application time zone.
 *
 * A wrong sentence sends a customer to a closed door: a week that is not understood as a whole is shown as typed,
 * with no state, and a day nothing is known about is never counted as open or closed. That includes a statutory
 * holiday on an open weekday, unless an old holiday row covers it. A date exception always wins.
 */
final readonly class BranchHours
{
    private const LOOK_AHEAD_DAYS = 14;

    private const SOON_DAYS = 21;

    private const SOON_LIMIT = 3;

    /**
     * @param  list<array{day: string, hours: string, closed: bool, today: bool, reason: ?string}>  $week
     * @param  list<array{date: string, reason: ?string, hours: string, closed: bool}>  $soon
     * @param  list<array{label: string, hours: string, short: string, closed: bool}>  $grouped  `short` is the label
     *                                                                                           for narrow cards
     * @param  list<array{date: string, reason: ?string, hours: string, closed: bool}>  $upcoming  the next exceptions
     *                                                                                             from today, for cards
     *                                                                                             that show no dated week
     */
    public function __construct(
        public ?string $state = null,
        public ?string $stateShort = null,
        public ?bool $open = null,
        public bool $readable = false,
        public array $week = [],
        public array $soon = [],
        public array $grouped = [],
        public ?string $note = null,
        public array $upcoming = [],
    ) {}

    public static function for(Location $branch, ?CarbonInterface $now = null): self
    {
        $now = CarbonImmutable::instance($now ?? now())->setTimezone((string) config('app.timezone'));

        $weekly = WeeklyHours::from($branch->opening_hours);
        $exceptions = OpeningExceptions::byDate($branch->opening_exceptions);
        $readable = $weekly->readable && $weekly->rows !== [];

        [$state, $stateShort, $open] = self::state($now, $readable ? $weekly->days : [], $weekly->holiday, $exceptions);

        // With no weekday at all (holiday rows only) there is no week to draw.
        $drawn = $readable && $weekly->days !== [];
        $soonFrom = $drawn ? $now->startOfWeek(CarbonInterface::MONDAY)->addDays(7) : $now;

        return new self(
            state: $state,
            stateShort: $stateShort,
            open: $open,
            readable: $readable,
            week: match (true) {
                $drawn => self::week($now, $weekly->days, $weekly->holiday, $exceptions),
                $readable => [],
                default => array_map(
                    fn (array $row): array => ['day' => $row['label'], 'hours' => $row['hours'], 'closed' => false, 'today' => false, 'reason' => null],
                    $weekly->rows,
                ),
            },
            soon: self::exceptions($now, $soonFrom, $exceptions),
            grouped: $readable ? self::grouped($weekly->days) : array_map(
                fn (array $row): array => $row + ['short' => $row['label'], 'closed' => false],
                $weekly->rows,
            ),
            note: $readable
                ? $weekly->noteWithLeftovers($branch->opening_note)
                : CategoryBlockData::text($branch->opening_note),
            upcoming: self::exceptions($now, $now, $exceptions, withWeekday: true),
        );
    }

    /**
     * @param  array<string, array{opens: string, closes: string}|false>  $days
     * @param  array{opens: string, closes: string}|false|null  $holiday
     * @param  array<string, array{value: array{opens: string, closes: string}|false|null, raw: string, reason: ?string}>  $exceptions
     * @return array{?string, ?string, ?bool} full text, short text, open
     */
    private static function state(CarbonImmutable $now, array $days, array|false|null $holiday, array $exceptions): array
    {
        $on = fn (CarbonImmutable $date): array|false|null => self::valueOn($date, $days, $holiday, $exceptions);

        $today = $on($now);

        if ($today === null) {
            return [null, null, null];
        }

        if ($today !== false) {
            $time = $now->format('H:i');

            if ($time < $today['opens']) {
                $at = ['time' => WeeklyHours::short($today['opens'])];

                return [__('storefront.hours.opens_today', $at), __('storefront.hours.opens_today_short', $at), false];
            }

            if ($time < $today['closes']) {
                $text = __('storefront.hours.open_until', ['time' => WeeklyHours::short($today['closes'])]);

                return [$text, $text, true];
            }
        }

        $closed = [__('storefront.hours.closed'), __('storefront.hours.closed'), false];

        for ($ahead = 1; $ahead <= self::LOOK_AHEAD_DAYS; $ahead++) {
            $date = $now->addDays($ahead);
            $value = $on($date);

            // A day nothing is known about: the next opening cannot be named.
            if ($value === null) {
                return $closed;
            }

            if ($value === false) {
                continue;
            }

            $time = ['time' => WeeklyHours::short($value['opens'])];

            if ($ahead === 1) {
                return [__('storefront.hours.opens_tomorrow', $time), __('storefront.hours.opens_tomorrow_short', $time), false];
            }

            $day = strtolower($date->englishDayOfWeek);

            // From a week ahead the weekday alone would name the wrong week.
            [$long, $short] = $ahead < 7
                ? [__('storefront.hours.days_on')[$day], __('storefront.hours.days_short')[$day]]
                : [__('storefront.hours.date_on', ['date' => self::date($date)]), self::date($date)];

            return [
                __('storefront.hours.opens_on', $time + ['day' => $long]),
                __('storefront.hours.opens_on_short', $time + ['day' => $short]),
                false,
            ];
        }

        return $closed;
    }

    /**
     * The branch on one date.
     *
     * @return array{opens: string, closes: string}|false|null 'HH:MM'; false = closed; null = nothing known
     */
    public static function on(Location $branch, CarbonInterface $date): array|false|null
    {
        $weekly = WeeklyHours::from($branch->opening_hours);

        return self::valueOn(
            CarbonImmutable::instance($date),
            $weekly->readable ? $weekly->days : [],
            $weekly->holiday,
            OpeningExceptions::byDate($branch->opening_exceptions),
        );
    }

    /**
     * @param  array<string, array{opens: string, closes: string}|false>  $days
     * @param  array{opens: string, closes: string}|false|null  $holiday
     * @param  array<string, array{value: array{opens: string, closes: string}|false|null, raw: string, reason: ?string}>  $exceptions
     * @return array{opens: string, closes: string}|false|null
     */
    private static function valueOn(CarbonImmutable $date, array $days, array|false|null $holiday, array $exceptions): array|false|null
    {
        $exception = $exceptions[$date->format('Y-m-d')] ?? null;

        return $exception !== null ? $exception['value'] : self::ordinary($date, $days, $holiday)[0];
    }

    /**
     * A date without an exception. The ordinary week says nothing about a statutory holiday, so "open" is not to be
     * believed on one: the holiday row decides, and without it nothing is known.
     *
     * @param  array<string, array{opens: string, closes: string}|false>  $days
     * @param  array{opens: string, closes: string}|false|null  $holiday
     * @return array{array{opens: string, closes: string}|false|null, ?string} value, holiday name when that rule applied
     */
    private static function ordinary(CarbonImmutable $date, array $days, array|false|null $holiday): array
    {
        $value = $days[$date->englishDayOfWeek] ?? null;
        $key = is_array($value) ? PolishHolidays::on($date) : null;

        return $key === null ? [$value, null] : [$holiday, __('opening_hours.holidays')[$key]];
    }

    /**
     * The current week, Monday to Sunday, holidays and exceptions applied.
     *
     * @param  array<string, array{opens: string, closes: string}|false>  $days
     * @param  array{opens: string, closes: string}|false|null  $holiday
     * @param  array<string, array{value: array{opens: string, closes: string}|false|null, raw: string, reason: ?string}>  $exceptions
     * @return list<array{day: string, hours: string, closed: bool, today: bool, reason: ?string}>
     */
    private static function week(CarbonImmutable $now, array $days, array|false|null $holiday, array $exceptions): array
    {
        $monday = $now->startOfWeek(CarbonInterface::MONDAY);
        $week = [];

        foreach (WeeklyHours::DAYS as $offset => $day) {
            $date = $monday->addDays($offset);
            $exception = $exceptions[$date->format('Y-m-d')] ?? null;
            [$value, $reason] = $exception !== null
                ? [$exception['value'], $exception['reason']]
                : self::ordinary($date, $days, $holiday);

            $week[] = [
                'day' => __('storefront.hours.days')[strtolower($day)],
                'hours' => self::hours($value, $exception['raw'] ?? ''),
                'closed' => $value === false,
                'today' => $date->isSameDay($now),
                'reason' => $reason,
            ];
        }

        return $week;
    }

    /**
     * The first few exceptions from $from to three weeks after now.
     *
     * @param  array<string, array{value: array{opens: string, closes: string}|false|null, raw: string, reason: ?string}>  $exceptions
     * @return list<array{date: string, reason: ?string, hours: string, closed: bool}>
     */
    private static function exceptions(CarbonImmutable $now, CarbonImmutable $from, array $exceptions, bool $withWeekday = false): array
    {
        $first = $from->format('Y-m-d');
        $last = $now->addDays(self::SOON_DAYS)->format('Y-m-d');
        $found = [];

        foreach ($exceptions as $date => $exception) {
            if ($date < $first || $date > $last) {
                continue;
            }

            $day = CarbonImmutable::createFromFormat('Y-m-d', $date, $now->timezone);

            $found[] = [
                'date' => $withWeekday
                    ? __('storefront.hours.date_with_weekday', ['weekday' => self::shortDay($day->englishDayOfWeek), 'date' => self::date($day)])
                    : self::date($day),
                'reason' => $exception['reason'],
                'hours' => self::hours($exception['value'], $exception['raw']),
                'closed' => $exception['value'] === false,
            ];

            if (count($found) === self::SOON_LIMIT) {
                break;
            }
        }

        return $found;
    }

    /**
     * The ordinary week with consecutive equal days joined; a day without information breaks the run.
     *
     * @param  array<string, array{opens: string, closes: string}|false>  $days
     * @return list<array{label: string, hours: string, short: string, closed: bool}>
     */
    private static function grouped(array $days): array
    {
        $runs = [];
        $previous = null;

        foreach (WeeklyHours::DAYS as $day) {
            $value = $days[$day] ?? null;

            if ($value !== null) {
                if ($value === $previous) {
                    $runs[array_key_last($runs)]['to'] = $day;
                } else {
                    $runs[] = ['from' => $day, 'to' => $day, 'value' => $value];
                }
            }

            $previous = $value;
        }

        return array_map(function (array $run): array {
            $single = $run['from'] === $run['to'];
            $label = $single
                ? __('storefront.hours.days')[strtolower($run['from'])]
                : __('storefront.hours.day_range', [
                    'from' => __('storefront.hours.days')[strtolower($run['from'])],
                    'to' => __('storefront.hours.days_to')[strtolower($run['to'])],
                ]);

            return [
                'label' => $label,
                'hours' => self::hours($run['value'], ''),
                // Only the first letter of the line is a capital: "Pon. – pt.".
                'short' => $single ? $label : __('storefront.hours.day_range', [
                    'from' => Str::ucfirst(self::shortDay($run['from'])),
                    'to' => self::shortDay($run['to']),
                ]),
                'closed' => $run['value'] === false,
            ];
        }, $runs);
    }

    /** "pon." in Polish, "Mon" in English. */
    private static function shortDay(string $day): string
    {
        return __('storefront.hours.days_short')[strtolower($day)];
    }

    /** @param array{opens: string, closes: string}|false|null $value */
    private static function hours(array|false|null $value, string $raw): string
    {
        return match (true) {
            $value === false => __('storefront.hours.closed'),
            $value === null => $raw !== '' ? $raw : __('storefront.hours.no_information'),
            default => WeeklyHours::range($value),
        };
    }

    /** "4 stycznia". */
    private static function date(CarbonImmutable $date): string
    {
        return __('storefront.hours.date', ['day' => $date->day, 'month' => __('storefront.hours.months')[$date->month]]);
    }
}
