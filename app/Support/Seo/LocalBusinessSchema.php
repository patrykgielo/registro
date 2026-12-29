<?php

declare(strict_types=1);

namespace App\Support\Seo;

use App\Models\Location;
use App\Support\Storefront\OpeningExceptions;
use App\Support\Storefront\OpeningHoursEditor;
use Illuminate\Support\Facades\Storage;

/** The JSON-LD of one branch. Wrong hours in Google send a customer to a closed door: what is unclear is left out. */
final class LocalBusinessSchema
{
    /** Safe to print inside a script tag. */
    public static function json(Location $branch): string
    {
        $street = trim(($branch->street ?? '').' '.($branch->building ?? ''));

        $schema = [
            '@context' => 'https://schema.org',
            '@type' => 'LocalBusiness',
            'name' => $branch->name,
        ];

        if ($street !== '' || ($branch->postal_code ?? '') !== '' || ($branch->city ?? '') !== '') {
            $schema['address'] = array_filter([
                '@type' => 'PostalAddress',
                'streetAddress' => $street !== '' ? $street : null,
                'postalCode' => $branch->postal_code ?: null,
                'addressLocality' => $branch->city ?: null,
                'addressCountry' => 'PL',
            ], fn (mixed $value): bool => $value !== null);
        }

        if ($branch->phone) {
            $schema['telephone'] = $branch->phone;
        }

        if ($branch->email) {
            $schema['email'] = $branch->email;
        }

        if ($branch->latitude !== null && $branch->longitude !== null) {
            $schema['geo'] = [
                '@type' => 'GeoCoordinates',
                'latitude' => (float) $branch->latitude,
                'longitude' => (float) $branch->longitude,
            ];
        }

        if ($branch->photo) {
            $schema['image'] = Storage::url($branch->photo);
        }

        $hours = [...self::weekly($branch->opening_hours), ...self::exceptions($branch->opening_exceptions)];

        if ($hours !== []) {
            $schema['openingHoursSpecification'] = $hours;
        }

        // Name, street and city are tenant text: with "<" and "&" hex-encoded they cannot close the script tag
        return (string) json_encode($schema, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** @return array<int, array<string, string>> */
    private static function weekly(mixed $stored): array
    {
        // The parser casts to string, which fails on a nested value.
        $rows = array_filter(
            is_array($stored) ? $stored : [],
            fn (mixed $row): bool => is_array($row)
                && is_scalar($row['label'] ?? '')
                && is_scalar($row['hours'] ?? ''),
        );

        return OpeningHoursParser::parseSpecifications($rows);
    }

    /**
     * Each date from today on as its own entry; closed all day is "00:00" to "00:00", as Google describes it.
     *
     * @return list<array<string, string>>
     */
    private static function exceptions(mixed $stored): array
    {
        $today = now()->setTimezone((string) config('app.timezone'))->format('Y-m-d');
        $entries = [];

        foreach (OpeningExceptions::byDate($stored) as $date => $exception) {
            if ($date < $today || $exception['value'] === null) {
                continue;
            }

            $value = $exception['value'] === false ? ['opens' => '00:00', 'closes' => '00:00'] : $exception['value'];

            $entries[] = [
                '@type' => 'OpeningHoursSpecification',
                'opens' => $value['opens'],
                'closes' => $value['closes'],
                'validFrom' => $date,
                'validThrough' => $date,
            ];
        }

        return array_slice($entries, 0, OpeningHoursEditor::MAX_EXCEPTIONS);
    }
}
