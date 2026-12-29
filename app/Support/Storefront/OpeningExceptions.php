<?php

declare(strict_types=1);

namespace App\Support\Storefront;

/** `locations.opening_exceptions` ({date, hours, reason}; older rows have no reason) by date. */
final class OpeningExceptions
{
    /**
     * @return array<string, array{value: array{opens: string, closes: string}|false|null, raw: string, reason: ?string}>
     *                                                                                                                    by 'Y-m-d', in date order
     */
    public static function byDate(mixed $stored): array
    {
        $found = [];

        foreach (is_array($stored) ? $stored : [] as $row) {
            if (! is_array($row) || ! self::isDate($row['date'] ?? null)) {
                continue;
            }

            $date = $row['date'];
            $hours = $row['hours'] ?? '';
            $empty = is_string($hours) && trim($hours) === '';

            $found[$date] = isset($found[$date])
                // Two answers for one day are no answer.
                ? ['value' => null, 'raw' => '', 'reason' => $found[$date]['reason']]
                : [
                    'value' => $empty ? false : WeeklyHours::parseHours($hours),
                    'raw' => (string) CategoryBlockData::text($hours),
                    'reason' => CategoryBlockData::text($row['reason'] ?? null),
                ];
        }

        ksort($found);

        return $found;
    }

    /** A real calendar date written 'Y-m-d'. */
    public static function isDate(mixed $date): bool
    {
        return is_string($date)
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $date, $part) === 1
            && checkdate((int) $part[2], (int) $part[3], (int) $part[1]);
    }
}
