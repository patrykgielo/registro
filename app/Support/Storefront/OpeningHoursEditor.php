<?php

declare(strict_types=1);

namespace App\Support\Storefront;

use Carbon\CarbonImmutable;

/**
 * Between the stored hours and the panel editor's state, both ways. The state comes back from the browser and is
 * untrusted: nothing here may assume its shape.
 *
 * A day is open, closed or unknown. An unknown day has no stored row, so saving another field of the branch never
 * publishes it as closed.
 */
final class OpeningHoursEditor
{
    public const MAX_EXCEPTIONS = 60;

    public const MAX_REASON = 60;

    public const CLOSED = 'Zamknięte';

    /** Stored labels are Polish whatever the panel's language: they are content, and the parser reads them. */
    private const LABELS = ['Poniedziałek', 'Wtorek', 'Środa', 'Czwartek', 'Piątek', 'Sobota', 'Niedziela'];

    /** "7", "7.30", "730", "07:30" → "7:00", "7:30"; null when it is not a time. */
    public static function time(mixed $value): ?string
    {
        // The length is checked first: no time is longer, and the pattern backtracks on long runs of spaces.
        if ((! is_string($value) && ! is_int($value)) || strlen((string) $value) > 10) {
            return null;
        }

        if (preg_match('/^\s*(\d{1,2})(?:\s*[:.,]?\s*(\d{2}))?\s*\z/', (string) $value, $part) !== 1) {
            return null;
        }

        $hour = (int) $part[1];
        $minute = (int) ($part[2] ?? 0);

        return $hour < 24 && $minute < 60 ? sprintf('%d:%02d', $hour, $minute) : null;
    }

    /** Minutes of a time already passed through time(). */
    public static function minutes(string $time): int
    {
        [$hour, $minute] = explode(':', $time);

        return 60 * (int) $hour + (int) $minute;
    }

    /**
     * A branch with neither hours nor a note starts closed all week. Otherwise a day without a row is unknown: the
     * note may be all that is left of an old entry.
     *
     * @return list<array{open: bool, unknown: bool, from: string, to: string}> Monday to Sunday
     */
    public static function weekState(mixed $stored, mixed $note = null): array
    {
        $weekly = WeeklyHours::from($stored);
        $empty = self::saidNothing($weekly, $note);

        return array_map(function (string $day) use ($weekly, $empty): array {
            $value = $weekly->days[$day] ?? null;

            return is_array($value)
                ? ['open' => true, 'unknown' => false, 'from' => WeeklyHours::short($value['opens']), 'to' => WeeklyHours::short($value['closes'])]
                : ['open' => false, 'unknown' => $value === null && ! $empty, 'from' => '', 'to' => ''];
        }, WeeklyHours::DAYS);
    }

    /**
     * One row per day that is open or closed. Null while there is nothing to say: no such day, or nothing but closed
     * days on a branch that had neither hours nor a note, which are only the editor's starting position.
     *
     * @return list<array{label: string, hours: string}>|null
     */
    public static function storedWeek(mixed $state, mixed $original, mixed $originalNote = null): ?array
    {
        $state = is_array($state) ? $state : [];
        $rows = [];
        $anyOpen = false;

        foreach (self::LABELS as $index => $label) {
            $day = is_array($state[$index] ?? null) ? $state[$index] : ['unknown' => true];

            if (self::isOpen($day)) {
                $hours = self::hours($day);
                $anyOpen = $anyOpen || $hours !== null;
            } else {
                $hours = self::isUnknown($day) ? null : self::CLOSED;
            }

            if ($hours !== null) {
                $rows[] = ['label' => $label, 'hours' => $hours];
            }
        }

        return $rows !== [] && ($anyOpen || ! self::saidNothing(WeeklyHours::from($original), $originalNote)) ? $rows : null;
    }

    /**
     * Stored exceptions from today on, plus the ones an old holiday row in $week stands for in the next twelve months.
     *
     * @return list<array{date: string, reason: string, open: bool, from: string, to: string}>
     */
    public static function exceptionState(mixed $stored, string $today, mixed $week = null): array
    {
        $rows = [];

        foreach (is_array($stored) ? $stored : [] as $row) {
            if (! is_array($row) || ! OpeningExceptions::isDate($row['date'] ?? null) || $row['date'] < $today) {
                continue;
            }

            $raw = (string) CategoryBlockData::text($row['hours'] ?? null);
            $value = WeeklyHours::parseHours($raw);
            $open = $raw !== '' && $value !== false;

            $rows[] = [
                'date' => $row['date'],
                'reason' => (string) CategoryBlockData::text($row['reason'] ?? null),
                'open' => $open,
                // Hours that cannot be read stay in the field, where saving points at them.
                'from' => match (true) {
                    is_array($value) => WeeklyHours::short($value['opens']),
                    $open => $raw,
                    default => '',
                },
                'to' => is_array($value) ? WeeklyHours::short($value['closes']) : '',
            ];
        }

        $rows = [...$rows, ...self::holidayProposals(WeeklyHours::from($week), $today, array_column($rows, 'date'))];

        usort($rows, fn (array $a, array $b): int => $a['date'] <=> $b['date']);

        return $rows;
    }

    /**
     * @param  list<string>  $taken  dates that already have an exception
     * @return list<array{date: string, reason: string, open: bool, from: string, to: string}>
     */
    private static function holidayProposals(WeeklyHours $weekly, string $today, array $taken): array
    {
        $value = $weekly->holiday;

        if ($value === null) {
            return [];
        }

        $rows = [];

        foreach (PolishHolidays::nextTwelveMonths(CarbonImmutable::parse($today)) as $date => $key) {
            // A weekday that is closed anyway stays closed.
            if (in_array($date, $taken, true) || ($weekly->days[CarbonImmutable::parse($date)->englishDayOfWeek] ?? null) === false) {
                continue;
            }

            $rows[] = [
                'date' => $date,
                'reason' => __('opening_hours.holidays')[$key],
                'open' => is_array($value),
                'from' => is_array($value) ? WeeklyHours::short($value['opens']) : '',
                'to' => is_array($value) ? WeeklyHours::short($value['closes']) : '',
            ];
        }

        return $rows;
    }

    /**
     * Past days are left out.
     *
     * @return list<array{date: string, hours: ?string, reason: ?string}>|null
     */
    public static function storedExceptions(mixed $state, string $today): ?array
    {
        $rows = [];

        foreach (is_array($state) ? $state : [] as $row) {
            if (! is_array($row) || ! OpeningExceptions::isDate($row['date'] ?? null) || $row['date'] < $today) {
                continue;
            }

            $open = self::isOpen($row);
            $hours = $open ? self::hours($row) : null;

            if ($open && $hours === null) {
                continue;
            }

            $reason = CategoryBlockData::text($row['reason'] ?? null);

            $rows[] = [
                'date' => $row['date'],
                'hours' => $hours,
                'reason' => $reason === null ? null : mb_substr($reason, 0, self::MAX_REASON),
            ];
        }

        usort($rows, fn (array $a, array $b): int => $a['date'] <=> $b['date']);

        return $rows === [] ? null : array_slice($rows, 0, self::MAX_EXCEPTIONS);
    }

    private static function saidNothing(WeeklyHours $weekly, mixed $note): bool
    {
        return $weekly->rows === [] && CategoryBlockData::text($note) === null;
    }

    /** @param array<mixed> $row */
    public static function isOpen(array $row): bool
    {
        return filter_var($row['open'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /** @param array<mixed> $row */
    public static function isUnknown(array $row): bool
    {
        return filter_var($row['unknown'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /** @param array<mixed> $row  "7:00–17:00", or null when the two times do not make a range */
    private static function hours(array $row): ?string
    {
        $from = self::time($row['from'] ?? null);
        $to = self::time($row['to'] ?? null);

        return $from !== null && $to !== null && self::minutes($to) > self::minutes($from) ? "{$from}–{$to}" : null;
    }
}
