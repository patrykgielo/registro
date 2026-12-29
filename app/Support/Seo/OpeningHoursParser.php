<?php

declare(strict_types=1);

namespace App\Support\Seo;

/**
 * Turns the free-text `opening_hours` repeater (LocationForm.php:105-118 — two
 * plain TextInputs, "np. Pon–Pt" / "np. 7:00–17:00 lub »Zamknięte«") into
 * schema.org `OpeningHoursSpecification` entries, but ONLY when both the day
 * label and the hour range are unambiguous. Anything else (»Dni robocze«,
 * »Cały tydzień«, »na telefon«, »Zamknięte«, wrap-around ranges like
 * »Pt-Pon«) is silently skipped — wrong opening hours in Google are worse
 * than missing ones (a customer driving to a closed branch).
 *
 * Recognised as unambiguous:
 *  - Single day, Polish, with or without diacritics/trailing dot:
 *    poniedziałek/pon/pn, wtorek/wt, środa/sr, czwartek/czw, piątek/pt,
 *    sobota/sob/so, niedziela/niedziele/niedz/nie/ndz/nd.
 *  - A forward range of two such days ("Pon-Pt", "Pn.–Pt.", "Pon do Pt")
 *    where the start day is not later in the week than the end day —
 *    expanded to every day in between. Wrap-around ranges ("Pt-Pon") are
 *    rejected, not interpreted.
 *  - A list of days or ranges ("Wt, Czw", "Wtorek i czwartek"). Public
 *    holidays in a list ("Niedziela i święta") add no weekday.
 *  - Hours as `H[:MM]-H[:MM]` (`.` also separates minutes; any of -, –, —
 *    between the two, optional surrounding whitespace), each side a valid
 *    00-23:00-59 time — "7-17", "7.00–17.00", "07:00 - 19:00" all match.
 *    Anything without a parseable second boundary ("Zamknięte",
 *    "na telefon") does not.
 *
 * NOT interpreted, and deliberately so: "Weekend", "Dni robocze", "Cały
 * tydzień" (no literal day token to resolve), a label about holidays only,
 * and "Zamknięte" as an hours value (not a time range — the day is simply
 * omitted from the structured data rather than guessed at, which correctly
 * matches "no data" rather than fabricating a closed-day specification
 * schema.org would need a separate shape for).
 */
final class OpeningHoursParser
{
    private const DAY_MAP = [
        'poniedzialek' => 'Monday',
        'pon' => 'Monday',
        'pn' => 'Monday',
        'wtorek' => 'Tuesday',
        'wt' => 'Tuesday',
        'sroda' => 'Wednesday',
        'sr' => 'Wednesday',
        'czwartek' => 'Thursday',
        'czw' => 'Thursday',
        'piatek' => 'Friday',
        'pt' => 'Friday',
        'sobota' => 'Saturday',
        'sob' => 'Saturday',
        'so' => 'Saturday',
        'niedziela' => 'Sunday',
        'niedziele' => 'Sunday',
        'niedz' => 'Sunday',
        'nie' => 'Sunday',
        'ndz' => 'Sunday',
        'nd' => 'Sunday',
    ];

    /** "święta", "w święta", "dni świąteczne" (normalised). */
    private const HOLIDAY = '/^(?:we?\s+)?(?:dni\s+)?(?:swieta|swiateczne)$/';

    private const WEEK_ORDER = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    /**
     * @param  array<int, array{label?: string, hours?: string}>  $entries
     * @return array<int, array{'@type': string, dayOfWeek: string, opens: string, closes: string}>
     */
    public static function parseSpecifications(array $entries): array
    {
        $specifications = [];

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $days = self::resolveDays((string) ($entry['label'] ?? ''));
            $timeRange = self::splitTimeRangeForDisplay((string) ($entry['hours'] ?? ''));

            if ($days === null || $timeRange === null) {
                continue;
            }

            foreach ($days as $day) {
                $specifications[] = [
                    '@type' => 'OpeningHoursSpecification',
                    'dayOfWeek' => 'https://schema.org/'.$day,
                    'opens' => $timeRange['openIso'],
                    'closes' => $timeRange['closeIso'],
                ];
            }
        }

        return $specifications;
    }

    /**
     * Whether a raw `hours` value is an unambiguous time range — used by the
     * card view to decide whether to mark the text up with `<time>`,
     * independent of whether the paired `label` also resolves (a card can
     * legitimately show a `<time>`-wrapped range next to a day label that
     * still isn't confident enough for JSON-LD, e.g. a typo'd day name).
     */
    public static function isUnambiguousTimeRange(string $hours): bool
    {
        return self::splitTimeRangeForDisplay($hours) !== null;
    }

    /**
     * English day names a label covers, or null when it is not understood.
     *
     * @return array<int, string>|null
     */
    public static function days(string $label): ?array
    {
        return self::resolveDays($label);
    }

    /** A label about public holidays only, which no weekday stands for. */
    public static function isHolidayLabel(string $label): bool
    {
        $parts = self::labelParts($label);

        return $parts !== [] && array_filter($parts, fn (string $part): bool => ! preg_match(self::HOLIDAY, $part)) === [];
    }

    /** Whether holidays are named anywhere in the label, alone or next to days. */
    public static function mentionsHolidays(string $label): bool
    {
        return array_filter(self::labelParts($label), fn (string $part): bool => preg_match(self::HOLIDAY, $part) === 1) !== [];
    }

    /** @return array{opens: string, closes: string}|null 'HH:MM', not checked for order */
    public static function timeRange(string $hours): ?array
    {
        $range = self::splitTimeRangeForDisplay($hours);

        return $range === null ? null : ['opens' => $range['openIso'], 'closes' => $range['closeIso']];
    }

    public static function isClosedValue(string $hours): bool
    {
        return in_array(self::normalizeDayToken($hours), ['zamkniete', 'nieczynne', 'closed'], true);
    }

    /**
     * @return array{openRaw: string, closeRaw: string, separator: string, openIso: string, closeIso: string}|null
     */
    private static function splitTimeRangeForDisplay(string $hours): ?array
    {
        $trimmed = trim($hours);

        if ($trimmed === '') {
            return null;
        }

        if (! preg_match(
            '/^(\d{1,2}(?:[:.]\d{2})?)\s*([\-\x{2013}\x{2014}])\s*(\d{1,2}(?:[:.]\d{2})?)$/u',
            $trimmed,
            $matches
        )) {
            return null;
        }

        $openIso = self::normalizeTime($matches[1]);
        $closeIso = self::normalizeTime($matches[3]);

        if ($openIso === null || $closeIso === null) {
            return null;
        }

        return [
            'openRaw' => $matches[1],
            'closeRaw' => $matches[3],
            'separator' => $matches[2],
            'openIso' => $openIso,
            'closeIso' => $closeIso,
        ];
    }

    private static function normalizeTime(string $value): ?string
    {
        if (! preg_match('/^(\d{1,2})(?:[:.](\d{2}))?$/', $value, $matches)) {
            return null;
        }

        $hour = (int) $matches[1];
        $minute = isset($matches[2]) ? (int) $matches[2] : 0;

        if ($hour > 23 || $minute > 59) {
            return null;
        }

        return sprintf('%02d:%02d', $hour, $minute);
    }

    /**
     * @return array<int, string>|null
     */
    private static function resolveDays(string $label): ?array
    {
        $found = [];

        foreach (self::labelParts($label) as $part) {
            if (preg_match(self::HOLIDAY, $part)) {
                continue;
            }

            $days = self::resolveRange($part);

            if ($days === null) {
                return null;
            }

            $found = [...$found, ...$days];
        }

        // Week order, each day once.
        return $found === [] ? null : array_values(array_intersect(self::WEEK_ORDER, $found));
    }

    /** @return list<string> the normalised items of a list label ("wt, czw", "wtorek i czwartek") */
    private static function labelParts(string $label): array
    {
        $normalized = self::normalizeDayToken($label);

        if ($normalized === '') {
            return [];
        }

        $parts = preg_split('/\s*(?:,|\bi\b|\boraz\b)\s*/u', $normalized);

        return $parts === false ? [] : array_map(fn (string $part): string => rtrim($part, '. '), $parts);
    }

    /**
     * One day or one forward range.
     *
     * @return array<int, string>|null
     */
    private static function resolveRange(string $part): ?array
    {
        if (isset(self::DAY_MAP[$part])) {
            return [self::DAY_MAP[$part]];
        }

        if (! preg_match('/^(.+?)\s*(?:[\-\x{2013}\x{2014}]|do)\s*(.+)$/u', $part, $matches)) {
            return null;
        }

        // "Pon.-Pt.": the dot of the first day sits inside the range.
        $start = self::DAY_MAP[rtrim($matches[1], '. ')] ?? null;
        $end = self::DAY_MAP[rtrim($matches[2], '. ')] ?? null;

        if ($start === null || $end === null) {
            return null;
        }

        $startIndex = array_search($start, self::WEEK_ORDER, true);
        $endIndex = array_search($end, self::WEEK_ORDER, true);

        if ($startIndex > $endIndex) {
            // Wrap-around range (e.g. "Pt-Pon") — not interpreted, see class docblock.
            return null;
        }

        return array_slice(self::WEEK_ORDER, $startIndex, $endIndex - $startIndex + 1);
    }

    private static function normalizeDayToken(string $value): string
    {
        $value = mb_strtolower(trim($value), 'UTF-8');
        $value = rtrim($value, '.');

        return strtr($value, [
            'ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n',
            'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z',
        ]);
    }
}
