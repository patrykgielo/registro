<?php

declare(strict_types=1);

namespace App\Support\Storefront;

use App\Support\Seo\OpeningHoursParser;

/**
 * `locations.opening_hours` (free text rows {label, hours}) read as weekdays. The storefront and the editor share
 * this one reading, so what the site shows before a save is what the editor offers to save.
 *
 * A day's value is a range, false (closed) or absent (no information).
 */
final readonly class WeeklyHours
{
    public const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    /**
     * @param  array<string, array{opens: string, closes: string}|false>  $days  by English day name
     * @param  list<array{label: string, hours: string}>  $rows  as typed, empty ones left out
     * @param  list<string>  $leftovers  rows (or parts of them) that no day can stand for, as "label: hours"
     * @param  bool  $readable  every row was understood; rows about holidays only do not count
     * @param  array{opens: string, closes: string}|false|null  $holiday  what the rows naming holidays say; null = nothing usable
     * @param  list<string>  $holidayLines  leftovers that are there only for the holidays $holiday stands for
     */
    public function __construct(
        public array $days,
        public array $rows,
        public array $leftovers,
        public bool $readable,
        public array|false|null $holiday = null,
        public array $holidayLines = [],
    ) {}

    public static function from(mixed $stored): self
    {
        $rows = [];

        foreach (is_array($stored) ? $stored : [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $label = CategoryBlockData::text($row['label'] ?? null);
            $hours = CategoryBlockData::text($row['hours'] ?? null);

            if ($label !== null || $hours !== null) {
                $rows[] = ['label' => (string) $label, 'hours' => (string) $hours];
            }
        }

        $days = [];
        $claims = [];
        $leftover = [];
        $readable = true;
        $holidays = [];

        foreach ($rows as $index => $row) {
            if (OpeningHoursParser::isHolidayLabel($row['label'])) {
                $leftover[$index] = true;
                $holidays[$index] = self::parseHours($row['hours']);

                continue;
            }

            $named = OpeningHoursParser::days($row['label']);
            $value = self::parseHours($row['hours']);

            foreach ($named ?? [] as $day) {
                $claims[$day][] = $index;
            }

            if ($named === null || $value === null) {
                $leftover[$index] = true;
                $readable = false;

                continue;
            }

            // "Sunday and holidays": the day is taken over, the rest of the label would be lost.
            if (OpeningHoursParser::mentionsHolidays($row['label'])) {
                $leftover[$index] = true;
                $holidays[$index] = $value;
            }

            foreach ($named as $day) {
                $days[$day] = $value;
            }
        }

        $contested = [];

        // Two rows for one day: neither can be believed.
        foreach ($claims as $day => $indexes) {
            if (count($indexes) > 1) {
                unset($days[$day]);
                $readable = false;

                foreach ($indexes as $index) {
                    $leftover[$index] = true;
                }

                // The row stays in the note for its day, whatever it says about holidays.
                $contested = [...$contested, ...$indexes];
            }
        }

        ksort($leftover);

        $line = fn (int $index): string => implode(': ', array_filter(
            [rtrim($rows[$index]['label'], ': '), $rows[$index]['hours']],
            fn (string $part): bool => $part !== '',
        ));

        // Holiday rows that disagree decide nothing.
        $holiday = null;
        $values = array_values($holidays);

        if ($values !== [] && array_filter($values, fn (mixed $value): bool => $value !== $values[0]) === []) {
            $holiday = $values[0];
        }

        return new self(
            days: $days,
            rows: $rows,
            leftovers: array_map($line, array_keys($leftover)),
            readable: $readable,
            holiday: $holiday,
            holidayLines: $holiday === null ? [] : array_map($line, array_values(array_diff(array_keys($holidays), $contested))),
        );
    }

    /** @return array{opens: string, closes: string}|false|null 'HH:MM'; false = closed; null = not understood */
    public static function parseHours(mixed $hours): array|false|null
    {
        if (! is_string($hours)) {
            return null;
        }

        if (OpeningHoursParser::isClosedValue($hours)) {
            return false;
        }

        $range = OpeningHoursParser::timeRange($hours);

        return $range === null || $range['closes'] <= $range['opens'] ? null : $range;
    }

    /** "07:00" → "7:00". */
    public static function short(string $time): string
    {
        return (int) substr($time, 0, 2).substr($time, 2);
    }

    /** @param array{opens: string, closes: string} $range */
    public static function range(array $range): string
    {
        return self::short($range['opens']).'–'.self::short($range['closes']);
    }

    /**
     * The branch note with the rows no day stands for, each line once. The editor turns holiday rows into date
     * exceptions and must not repeat them here.
     */
    public function noteWithLeftovers(mixed $note, bool $holidaysAsExceptions = false): ?string
    {
        $lines = is_string($note) ? preg_split('/\R/u', trim($note)) ?: [] : [];
        $lines = array_values(array_filter(array_map(trim(...), $lines), fn (string $line): bool => $line !== ''));

        foreach (array_diff($this->leftovers, $holidaysAsExceptions ? $this->holidayLines : []) as $line) {
            if (! in_array($line, $lines, true)) {
                $lines[] = $line;
            }
        }

        return $lines === [] ? null : implode("\n", $lines);
    }
}
