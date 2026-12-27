<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use App\Support\Media\LogoUploadStorer;
use App\Support\Media\SvgLogoSanitizer;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\Support\LogoImageFixtures;
use Tests\TestCase;

/**
 * The one check -> store -> sanitise sequence behind every logo field. Nothing here needs a database.
 */
class LogoUploadStorerTest extends TestCase
{
    use LogoImageFixtures;

    private const STATE_PATH = 'data.appearance.footer_logo';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    private function storer(): LogoUploadStorer
    {
        return app(LogoUploadStorer::class);
    }

    /** @return list<string> */
    private function storedLogos(): array
    {
        return Storage::disk('public')->allFiles('settings/logos');
    }

    public function test_a_valid_png_is_stored_in_the_logos_directory_of_the_public_disk(): void
    {
        $path = $this->storer()->store(self::upload('logo.png', self::pngBytes()), self::STATE_PATH);

        $this->assertStringStartsWith('settings/logos/', $path);
        Storage::disk('public')->assertExists($path);
        $this->assertSame(self::pngBytes(), Storage::disk('public')->get($path));
        $this->assertSame([$path], $this->storedLogos());
    }

    public function test_webp_and_jpeg_are_stored_too(): void
    {
        $webp = $this->storer()->store(self::upload('logo.webp', self::webpBytes()), self::STATE_PATH);
        $jpeg = $this->storer()->store(self::upload('logo.jpg', self::jpegBytes()), self::STATE_PATH);

        Storage::disk('public')->assertExists($webp);
        Storage::disk('public')->assertExists($jpeg);
        $this->assertCount(2, $this->storedLogos());
    }

    public function test_raster_images_never_reach_the_svg_sanitiser(): void
    {
        $this->mock(SvgLogoSanitizer::class, function ($mock): void {
            $mock->shouldNotReceive('sanitizeStoredFile');
        });

        $this->storer()->store(self::upload('logo.png', self::pngBytes()), self::STATE_PATH);

        $this->assertCount(1, $this->storedLogos());
    }

    public function test_an_impostor_throws_a_validation_error_on_the_given_state_path_and_stores_nothing(): void
    {
        $this->app->setLocale('pl');

        try {
            $this->storer()->store(self::upload('logo.png', self::wavBytes()), self::STATE_PATH);
            $this->fail('A WAV renamed logo.png must be rejected.');
        } catch (ValidationException $e) {
            $this->assertSame([self::STATE_PATH], array_keys($e->errors()));
            $this->assertSame([__('rules.logo_image.signature')], $e->errors()[self::STATE_PATH]);
        }

        $this->assertSame([], $this->storedLogos());
    }

    public function test_the_error_key_follows_the_state_path_it_is_given(): void
    {
        foreach (['data.appearance.header_logo', 'data.appearance.footer_logo', 'anything.else'] as $statePath) {
            try {
                $this->storer()->store(self::upload('logo.jpg', self::textBytes()), $statePath);
                $this->fail("A text file must be rejected for {$statePath}.");
            } catch (ValidationException $e) {
                $this->assertSame([$statePath], array_keys($e->errors()));
            }
        }

        $this->assertSame([], $this->storedLogos());
    }

    public function test_assert_acceptable_alone_stores_nothing_and_passes_for_a_logo(): void
    {
        $this->storer()->assertAcceptable(self::upload('logo.png', self::pngBytes()), self::STATE_PATH);
        $this->storer()->assertAcceptable(self::upload('logo.svg', self::cleanSvg()), self::STATE_PATH);

        $this->assertSame([], $this->storedLogos());

        $this->expectException(ValidationException::class);
        $this->storer()->assertAcceptable(self::upload('logo.png', self::aviBytes()), self::STATE_PATH);
    }

    public function test_an_svg_goes_through_the_shared_sanitiser(): void
    {
        $this->mock(SvgLogoSanitizer::class, function ($mock): void {
            $mock->shouldReceive('sanitizeStoredFile')
                ->once()
                ->with(Mockery::pattern('#^settings/logos/[^/]+\.svg$#'));
        });

        $path = $this->storer()->store(self::upload('logo.svg', self::cleanSvg()), self::STATE_PATH);

        Storage::disk('public')->assertExists($path);
    }

    public function test_a_dirty_svg_is_stored_sanitised_by_the_real_sanitiser(): void
    {
        $dirty = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(2)</script>'
            .'<path d="M0 0h10v10H0z"/></svg>';

        $path = $this->storer()->store(self::upload('logo.svg', $dirty), self::STATE_PATH);

        $stored = Storage::disk('public')->get($path);
        $this->assertStringNotContainsStringIgnoringCase('<script', $stored);
        $this->assertStringNotContainsStringIgnoringCase('onload', $stored);
        $this->assertStringContainsString('d="M0 0h10v10H0z"', $stored);
    }
}
