<?php

declare(strict_types=1);

namespace App\Support\Storefront;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/** Statutory days off in Poland. */
final class PolishHolidays
{
    /**
     * Those from $from (inclusive) to a year later (exclusive).
     *
     * @return array<string, string> 'Y-m-d' => key of opening_hours.holidays, in date order
     */
    public static function nextTwelveMonths(CarbonInterface $from): array
    {
        $first = $from->format('Y-m-d');
        $end = CarbonImmutable::instance($from)->addYearNoOverflow()->format('Y-m-d');

        $found = array_filter(
            self::inYear($from->year) + self::inYear($from->year + 1),
            fn (string $date): bool => $date >= $first && $date < $end,
            ARRAY_FILTER_USE_KEY,
        );

        ksort($found);

        return $found;
    }

    /** Key of opening_hours.holidays, or null on an ordinary date. */
    public static function on(CarbonInterface $date): ?string
    {
        return self::inYear($date->year)[$date->format('Y-m-d')] ?? null;
    }

    /** @return array<string, string> */
    public static function inYear(int $year): array
    {
        $easter = self::easter($year);

        $holidays = [
            "{$year}-01-01" => 'new_year',
            "{$year}-01-06" => 'epiphany',
            $easter->format('Y-m-d') => 'easter',
            $easter->addDay()->format('Y-m-d') => 'easter_monday',
            "{$year}-05-01" => 'labour_day',
            "{$year}-05-03" => 'constitution_day',
            $easter->addDays(49)->format('Y-m-d') => 'pentecost',
            $easter->addDays(60)->format('Y-m-d') => 'corpus_christi',
            "{$year}-08-15" => 'assumption',
            "{$year}-11-01" => 'all_saints',
            "{$year}-11-11" => 'independence_day',
            "{$year}-12-24" => 'christmas_eve',
            "{$year}-12-25" => 'christmas',
            "{$year}-12-26" => 'second_christmas',
        ];

        ksort($holidays);

        return $holidays;
    }

    /** Gregorian computus (Meeus/Jones/Butcher); no dependency on ext-calendar. */
    private static function easter(int $year): CarbonImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
        $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - $c % 4) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $n = $h + $l - 7 * $m + 114;

        return CarbonImmutable::create($year, intdiv($n, 31), $n % 31 + 1);
    }
}
