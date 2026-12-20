<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Http\UploadedFile;

/**
 * Logo files of an EXACT byte size, for the 1 MB server-side limit.
 *
 * Every raster file keeps its real magic bytes (so the signature check passes) and is padded to the
 * requested length; the SVG is padded inside a comment so it stays well-formed. The limit is spelled
 * out here as a literal on purpose: an oracle that is not read from `LogoUploadStorer::MAX_KILOBYTES`
 * cannot drift together with the implementation it is checking.
 *
 * Uses {@see LogoImageFixtures}; a test class should use THIS trait only (not both).
 */
trait LogoSizeFixtures
{
    use LogoImageFixtures;

    /** 1 MB as the user means it: 1024 KB of 1024 bytes. */
    private const LIMIT_BYTES = 1_048_576;

    /** The first byte count the server must refuse. */
    private const OVER_LIMIT_BYTES = 1_048_577;

    /**
     * @param  'png'|'jpeg'|'webp'  $format
     */
    private static function rasterOfSize(string $format, int $bytes): string
    {
        $content = match ($format) {
            'png' => self::pngBytes().str_repeat("\x00", $bytes - strlen(self::pngBytes())),
            'jpeg' => self::jpegBytes().str_repeat("\x00", $bytes - strlen(self::jpegBytes())),
            // A well-formed container: RIFF size = file size - 8, VP8L chunk size = file size - 20.
            'webp' => 'RIFF'.pack('V', $bytes - 8).'WEBP'.'VP8L'.pack('V', $bytes - 20).str_repeat("\x00", $bytes - 20),
        };

        // A defect in this helper would otherwise surface as a misleading assertion elsewhere.
        if (strlen($content) !== $bytes) {
            throw new \LogicException("rasterOfSize({$format}, {$bytes}) produced ".strlen($content).' bytes.');
        }

        return $content;
    }

    private static function svgOfSize(int $bytes): string
    {
        $head = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><!--';
        $tail = '--><path d="M0 0h10v10H0z"/></svg>';

        $content = $head.str_repeat(' ', $bytes - strlen($head) - strlen($tail)).$tail;

        if (strlen($content) !== $bytes) {
            throw new \LogicException("svgOfSize({$bytes}) produced ".strlen($content).' bytes.');
        }

        return $content;
    }

    /** A byte-exact fake upload of a padded raster image. */
    private static function rasterUpload(string $format, int $bytes, ?string $name = null): UploadedFile
    {
        return self::upload($name ?? "logo.{$format}", self::rasterOfSize($format, $bytes));
    }
}
