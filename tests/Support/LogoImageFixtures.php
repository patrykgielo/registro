<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Http\UploadedFile;

/**
 * Byte-exact stand-ins for the files a logo upload meets, shared by the signature tests.
 *
 * The valid raster images carry the real magic bytes (the PNG is a genuine 1x1 image); the impostors
 * are what the check exists for: a WAV / AVI also start with `RIFF`, so a bare `RIFF` prefix would
 * wave them through as WebP.
 */
trait LogoImageFixtures
{
    private static function pngBytes(): string
    {
        return base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
            true
        );
    }

    private static function jpegBytes(): string
    {
        return "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00\xFF\xD9";
    }

    /** `RIFF` + little-endian size + `WEBP` + a lossless chunk header and padding. */
    private static function webpBytes(): string
    {
        return 'RIFF'.pack('V', 22).'WEBP'.'VP8L'.pack('V', 10).str_repeat("\x00", 10);
    }

    /** Same container prefix as WebP, different form type at offset 8. */
    private static function wavBytes(): string
    {
        return 'RIFF'.pack('V', 36).'WAVE'.'fmt '.pack('V', 16).str_repeat("\x00", 16);
    }

    private static function aviBytes(): string
    {
        return 'RIFF'.pack('V', 36).'AVI '.'LIST'.pack('V', 16).str_repeat("\x00", 16);
    }

    private static function gifBytes(): string
    {
        return "GIF89a\x01\x00\x01\x00\x00\x00\x00;";
    }

    private static function textBytes(): string
    {
        return "This is not an image.\nIt is only named like one.\n";
    }

    private static function cleanSvg(): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><path d="M0 0h10v10H0z"/></svg>';
    }

    /**
     * A fake upload with exactly these bytes, whatever its name says. Livewire's `->set()` turns
     * the same object into the page's TemporaryUploadedFile.
     */
    private static function upload(string $name, string $bytes): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $bytes);
    }
}
