<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Media;

use App\Support\Media\RasterImageSignature;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LogoImageFixtures;

/**
 * Pins what counts as a PNG / WebP / JPEG by CONTENT. The WebP rule is the delicate one: `RIFF` alone
 * is also WAV and AVI, so the form type at offset 8 must read `WEBP`.
 */
class RasterImageSignatureTest extends TestCase
{
    use LogoImageFixtures;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/raster-signature-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);

        parent::tearDown();
    }

    private function fileWith(string $bytes, string $name = 'logo.bin'): string
    {
        $path = $this->dir.'/'.$name;
        file_put_contents($path, $bytes);

        return $path;
    }

    /** @return array<string, array{string, string}> [bytes, expected format] */
    public static function acceptedFiles(): array
    {
        return [
            'PNG (real 1x1 image)' => [self::pngBytes(), RasterImageSignature::PNG],
            'PNG, signature only' => ["\x89PNG\x0D\x0A\x1A\x0A", RasterImageSignature::PNG],
            'JPEG (JFIF)' => [self::jpegBytes(), RasterImageSignature::JPEG],
            'JPEG, three-byte prefix only' => ["\xFF\xD8\xFF", RasterImageSignature::JPEG],
            'WebP (RIFF....WEBP + chunk)' => [self::webpBytes(), RasterImageSignature::WEBP],
            'WebP, exactly the 12-byte header' => ['RIFF'."\x00\x00\x00\x00".'WEBP', RasterImageSignature::WEBP],
        ];
    }

    #[DataProvider('acceptedFiles')]
    public function test_detects_the_format_from_the_bytes(string $bytes, string $expected): void
    {
        $this->assertSame($expected, RasterImageSignature::detect($this->fileWith($bytes)));
    }

    /** @return array<string, array{string}> */
    public static function rejectedFiles(): array
    {
        return [
            'WAV (RIFF....WAVE)' => [self::wavBytes()],
            'AVI (RIFF....AVI )' => [self::aviBytes()],
            'bare RIFF, four bytes' => ['RIFF'],
            'RIFF + size, no form type' => ['RIFF'."\x10\x00\x00\x00"],
            'WebP header cut one byte short' => ['RIFF'."\x00\x00\x00\x00".'WEB'],
            'WEBP at the wrong offset' => ['RIFFWEBP'."\x00\x00\x00\x00"],
            'plain text' => [self::textBytes()],
            'GIF89a' => [self::gifBytes()],
            'PNG signature truncated to four bytes' => ["\x89PNG"],
            'JPEG prefix truncated to two bytes' => ["\xFF\xD8"],
            'SVG markup (not a raster)' => [self::cleanSvg()],
            'empty file' => [''],
        ];
    }

    #[DataProvider('rejectedFiles')]
    public function test_everything_else_is_null(string $bytes): void
    {
        $this->assertNull(RasterImageSignature::detect($this->fileWith($bytes)));
    }

    public function test_the_file_name_is_irrelevant(): void
    {
        $this->assertSame(
            RasterImageSignature::PNG,
            RasterImageSignature::detect($this->fileWith(self::pngBytes(), 'logo.txt'))
        );
        $this->assertNull(RasterImageSignature::detect($this->fileWith(self::wavBytes(), 'logo.webp')));
    }

    public function test_a_missing_path_is_null(): void
    {
        $this->assertNull(RasterImageSignature::detect($this->dir.'/does-not-exist.png'));
    }

    public function test_a_directory_is_null(): void
    {
        $this->assertNull(RasterImageSignature::detect($this->dir));
    }

    public function test_null_and_empty_path_are_null(): void
    {
        $this->assertNull(RasterImageSignature::detect(null));
        $this->assertNull(RasterImageSignature::detect(''));
    }
}
