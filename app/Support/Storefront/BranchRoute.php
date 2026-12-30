<?php

declare(strict_types=1);

namespace App\Support\Storefront;

use App\Models\Location;

/** The Google Maps navigation link to a branch: no API key, no cost. */
final class BranchRoute
{
    /** Coordinates when both are set, else the address as text; null when there is neither. */
    public static function url(Location $branch): ?string
    {
        $destination = $branch->latitude !== null && $branch->longitude !== null
            ? self::coordinate($branch->latitude).','.self::coordinate($branch->longitude)
            : $branch->formattedAddress();

        return $destination === '' ? null : 'https://www.google.com/maps/dir/?api=1&destination='.rawurlencode($destination);
    }

    /** "52.22970000" (the decimal:8 cast) → "52.2297". */
    private static function coordinate(string $value): string
    {
        return str_contains($value, '.') ? rtrim(rtrim($value, '0'), '.') : $value;
    }
}
