<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use App\Support\Media\LogoUploadStorer;
use App\Support\Media\SvgLogoSanitizer;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LogoSizeFixtures;
use Tests\TestCase;

/**
 * The server-side 1 MB logo limit, judged by LogoUploadStorer before anything is stored.
 *
 * The client-side `->maxSize()` of a FileUpload is a convenience only: a request that skips the browser
 * is bound by nothing else. The limit is 1024 KB of 1024 bytes (Laravel's `max:` unit), so the byte
 * count 1,048,576 passes and 1,048,577 does not. Nothing here needs a database.
 */
class LogoUploadStorerSizeLimitTest extends TestCase
{
    use LogoSizeFixtures;

    private const STATE_PATH = 'data.appearance.header_logo';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        $this->app->setLocale('pl');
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

    /** @return array<string, array{'png'|'jpeg'|'webp'}> */
    public static function rasterFormats(): array
    {
        return ['PNG' => ['png'], 'JPEG' => ['jpeg'], 'WebP' => ['webp']];
    }

    private function assertRejectedAsTooBig(callable $attempt, string $statePath = self::STATE_PATH): void
    {
        try {
            $attempt();
            $this->fail('A logo over the limit must be rejected.');
        } catch (ValidationException $e) {
            $this->assertSame([$statePath], array_keys($e->errors()));
            $this->assertSame([__('rules.logo_image.max_size', ['max' => '1 MB'])], $e->errors()[$statePath]);
        }
    }

    // ---------------------------------------------------------------------------------------------
    // Boundary
    // ---------------------------------------------------------------------------------------------

    public function test_the_fixtures_really_are_the_byte_counts_they_claim(): void
    {
        foreach (['png', 'jpeg', 'webp'] as $format) {
            $this->assertSame(1_048_576, strlen(self::rasterOfSize($format, self::LIMIT_BYTES)));
            $this->assertSame(1_048_577, self::rasterUpload($format, self::OVER_LIMIT_BYTES)->getSize());
        }
        $this->assertSame(1_048_576, self::upload('logo.svg', self::svgOfSize(self::LIMIT_BYTES))->getSize());
    }

    #[DataProvider('rasterFormats')]
    public function test_a_file_of_exactly_one_megabyte_passes_and_is_stored(string $format): void
    {
        $file = self::rasterUpload($format, self::LIMIT_BYTES);
        $this->assertSame(1_048_576, $file->getSize());

        $this->storer()->assertAcceptable($file, self::STATE_PATH);

        $path = $this->storer()->store($file, self::STATE_PATH);

        Storage::disk('public')->assertExists($path);
        $this->assertSame(1_048_576, Storage::disk('public')->size($path));
    }

    #[DataProvider('rasterFormats')]
    public function test_one_byte_over_one_megabyte_is_rejected_with_the_size_message(string $format): void
    {
        $file = self::rasterUpload($format, self::OVER_LIMIT_BYTES);
        $this->assertSame(1_048_577, $file->getSize());

        $this->assertRejectedAsTooBig(fn () => $this->storer()->assertAcceptable($file, self::STATE_PATH));
    }

    #[DataProvider('rasterFormats')]
    public function test_one_byte_under_one_megabyte_passes(string $format): void
    {
        $this->storer()->assertAcceptable(self::rasterUpload($format, self::LIMIT_BYTES - 1), self::STATE_PATH);

        $this->addToAssertionCount(1);
    }

    public function test_a_kilobyte_is_1024_bytes_not_1000(): void
    {
        // Between 1000 * 1000 (1 MB in SI units) and 1024 * 1024: a limit read as 1,000,000 bytes would
        // refuse it. 1,000,000 itself would pass under both readings, so it is not a case worth keeping.
        $this->storer()->assertAcceptable(self::rasterUpload('png', 1_048_000), self::STATE_PATH);

        $this->addToAssertionCount(1);
    }

    public function test_a_much_larger_file_is_rejected_too(): void
    {
        $this->assertRejectedAsTooBig(fn () => $this->storer()->assertAcceptable(
            self::rasterUpload('png', 2 * 1_048_576),
            self::STATE_PATH
        ));
    }

    // ---------------------------------------------------------------------------------------------
    // SVG
    // ---------------------------------------------------------------------------------------------

    public function test_an_svg_over_the_limit_is_rejected_with_the_size_message(): void
    {
        $this->assertRejectedAsTooBig(fn () => $this->storer()->store(
            self::upload('logo.svg', self::svgOfSize(self::OVER_LIMIT_BYTES)),
            self::STATE_PATH
        ));

        $this->assertSame([], $this->storedLogos());
    }

    public function test_an_svg_under_the_limit_still_goes_through_the_sanitiser(): void
    {
        $this->mock(SvgLogoSanitizer::class, function ($mock): void {
            $mock->shouldReceive('sanitizeStoredFile')->once();
        });

        $path = $this->storer()->store(self::upload('logo.svg', self::svgOfSize(self::LIMIT_BYTES)), self::STATE_PATH);

        Storage::disk('public')->assertExists($path);
        $this->assertSame(1_048_576, Storage::disk('public')->size($path));
    }

    public function test_an_oversized_svg_never_reaches_the_sanitiser(): void
    {
        $this->mock(SvgLogoSanitizer::class, function ($mock): void {
            $mock->shouldNotReceive('sanitizeStoredFile');
        });

        $this->expectException(ValidationException::class);

        $this->storer()->store(self::upload('logo.svg', self::svgOfSize(self::OVER_LIMIT_BYTES)), self::STATE_PATH);
    }

    // ---------------------------------------------------------------------------------------------
    // Size is judged before the signature
    // ---------------------------------------------------------------------------------------------

    public function test_too_big_and_wrong_content_reports_only_the_size(): void
    {
        // A WAV renamed logo.png, one byte over the limit: it fails BOTH checks.
        $bytes = self::wavBytes().str_repeat("\x00", self::OVER_LIMIT_BYTES - strlen(self::wavBytes()));
        $file = self::upload('logo.png', $bytes);
        $this->assertSame(1_048_577, $file->getSize());

        $this->assertRejectedAsTooBig(fn () => $this->storer()->assertAcceptable($file, self::STATE_PATH));
    }

    public function test_a_small_wrong_file_still_gets_the_signature_message_not_the_size_one(): void
    {
        try {
            $this->storer()->assertAcceptable(self::upload('logo.png', self::wavBytes()), self::STATE_PATH);
            $this->fail('A WAV renamed logo.png must still be rejected.');
        } catch (ValidationException $e) {
            $this->assertSame([__('rules.logo_image.signature')], $e->errors()[self::STATE_PATH]);
        }
    }

    // ---------------------------------------------------------------------------------------------
    // store()
    // ---------------------------------------------------------------------------------------------

    #[DataProvider('rasterFormats')]
    public function test_store_with_an_oversized_file_throws_and_stores_nothing(string $format): void
    {
        $this->assertRejectedAsTooBig(fn () => $this->storer()->store(
            self::rasterUpload($format, self::OVER_LIMIT_BYTES),
            self::STATE_PATH
        ));

        $this->assertSame([], $this->storedLogos());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_the_error_key_follows_the_state_path_for_the_size_message_too(): void
    {
        foreach (['data.appearance.header_logo', 'data.appearance.footer_logo'] as $statePath) {
            $this->assertRejectedAsTooBig(fn () => $this->storer()->store(
                self::rasterUpload('png', self::OVER_LIMIT_BYTES),
                $statePath
            ), $statePath);
        }
    }

    // ---------------------------------------------------------------------------------------------
    // Message and label
    // ---------------------------------------------------------------------------------------------

    public function test_the_label_is_one_megabyte(): void
    {
        $this->assertSame('1 MB', LogoUploadStorer::maxSizeLabel());
        $this->assertSame(1024, LogoUploadStorer::MAX_KILOBYTES);
    }

    /** @return array<string, array{int, string}> */
    public static function labels(): array
    {
        return [
            'one whole megabyte' => [1024, '1 MB'],
            'two whole megabytes' => [2048, '2 MB'],
            'not a whole number of megabytes' => [1536, '1536 KB'],
            'under a megabyte' => [512, '512 KB'],
        ];
    }

    #[DataProvider('labels')]
    public function test_the_label_is_whole_megabytes_or_else_kilobytes(int $kilobytes, string $expected): void
    {
        $this->assertSame($expected, LogoUploadStorer::maxSizeLabel($kilobytes));
    }

    public function test_the_label_without_an_argument_is_the_shared_limit(): void
    {
        $this->assertSame('1 MB', LogoUploadStorer::maxSizeLabel());
    }

    public function test_the_message_names_the_limit_in_polish_and_in_english(): void
    {
        $pl = __('rules.logo_image.max_size', ['max' => LogoUploadStorer::maxSizeLabel()], 'pl');
        $en = __('rules.logo_image.max_size', ['max' => LogoUploadStorer::maxSizeLabel()], 'en');

        $this->assertStringContainsString('1 MB', $pl);
        $this->assertStringContainsString('1 MB', $en);
        $this->assertStringNotContainsString(':max', $pl);
        $this->assertStringNotContainsString(':max', $en);
        $this->assertStringContainsString('Logo może mieć najwyżej 1 MB', $pl);
        $this->assertStringContainsString('The logo may be at most 1 MB', $en);
        $this->assertNotSame($pl, $en);
    }

    public function test_the_rejection_follows_the_application_locale(): void
    {
        $this->app->setLocale('en');

        try {
            $this->storer()->assertAcceptable(self::rasterUpload('png', self::OVER_LIMIT_BYTES), self::STATE_PATH);
            $this->fail('A logo over the limit must be rejected.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('The logo may be at most 1 MB', $e->errors()[self::STATE_PATH][0]);
        }
    }
}
