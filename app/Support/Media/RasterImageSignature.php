<?php

declare(strict_types=1);

namespace App\Support\Media;

/**
 * Magic-byte detection of the raster formats a logo upload may be (PNG, WebP, JPEG).
 *
 * Reads the file itself, never trusts the client's name, extension or declared MIME type.
 * WebP is checked strictly: `RIFF` + 4 size bytes + `WEBP` (a bare `RIFF` prefix is also WAV / AVI).
 *
 * Deliberately not `App\Support\Catalog\ImageInspector`: that one takes the downloaded BYTES, enforces
 * catalog size/dimension caps (including a 32 px minimum a small logo may legitimately miss) and throws
 * `ImageFetchException`s worded for the catalog importer. A logo upload needs only "what is this file".
 */
final class RasterImageSignature
{
    public const PNG = 'png';

    public const WEBP = 'webp';

    public const JPEG = 'jpeg';

    /** Enough for the longest signature (the 12-byte WebP header). */
    private const HEADER_LENGTH = 12;

    /**
     * @return self::PNG|self::WEBP|self::JPEG|null null = not one of the accepted raster formats (or unreadable)
     */
    public static function detect(?string $path): ?string
    {
        if ($path === null || $path === '' || ! is_file($path)) {
            return null;
        }

        $header = @file_get_contents($path, false, null, 0, self::HEADER_LENGTH);

        if ($header === false) {
            return null;
        }

        return match (true) {
            str_starts_with($header, "\x89PNG\x0D\x0A\x1A\x0A") => self::PNG,
            strlen($header) === self::HEADER_LENGTH
                && str_starts_with($header, 'RIFF')
                && substr($header, 8, 4) === 'WEBP' => self::WEBP,
            str_starts_with($header, "\xFF\xD8\xFF") => self::JPEG,
            default => null,
        };
    }
}
