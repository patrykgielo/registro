<?php

declare(strict_types=1);

namespace Tests\Unit\Rules;

use App\Rules\LogoImageSignature;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LogoImageFixtures;
use Tests\TestCase;

/**
 * The validation rule behind both logo FileUploads. It judges a freshly uploaded FILE by its bytes;
 * a stored path (the logo already saved) and an empty value are never its business.
 */
class LogoImageSignatureTest extends TestCase
{
    use LogoImageFixtures;

    private function passes(mixed $value): bool
    {
        return Validator::make(['logo' => $value], ['logo' => [new LogoImageSignature]])->passes();
    }

    /** @return array<string, array{string, string}> [file name, bytes] */
    public static function acceptableUploads(): array
    {
        return [
            'PNG' => ['logo.png', self::pngBytes()],
            'WebP' => ['logo.webp', self::webpBytes()],
            'JPEG' => ['logo.jpg', self::jpegBytes()],
            'SVG' => ['logo.svg', self::cleanSvg()],
            'PNG saved under a wrong extension' => ['logo.txt', self::pngBytes()],
        ];
    }

    #[DataProvider('acceptableUploads')]
    public function test_accepts_a_genuine_logo(string $name, string $bytes): void
    {
        $file = self::upload($name, $bytes);

        $this->assertTrue(LogoImageSignature::accepts($file));
        $this->assertTrue($this->passes($file));
    }

    /** @return array<string, array{string, string}> [file name, bytes] */
    public static function impostorUploads(): array
    {
        return [
            'WAV renamed logo.png' => ['logo.png', self::wavBytes()],
            'WAV renamed logo.webp' => ['logo.webp', self::wavBytes()],
            'AVI renamed logo.png' => ['logo.png', self::aviBytes()],
            'text renamed logo.jpg' => ['logo.jpg', self::textBytes()],
            'truncated PNG header' => ['logo.png', "\x89PNG"],
            'GIF renamed logo.png' => ['logo.png', self::gifBytes()],
            'empty file named logo.png' => ['logo.png', ''],
        ];
    }

    #[DataProvider('impostorUploads')]
    public function test_rejects_a_file_whose_content_is_not_a_supported_image(string $name, string $bytes): void
    {
        $file = self::upload($name, $bytes);

        $this->assertFalse(LogoImageSignature::accepts($file));
        $this->assertFalse($this->passes($file));
    }

    public function test_a_stored_path_and_empty_values_pass_untouched(): void
    {
        // The form still holds the already-saved logo as a plain string: re-saving must not be blocked.
        $this->assertTrue($this->passes('settings/logos/already-stored.png'));
        $this->assertTrue(LogoImageSignature::accepts('settings/logos/already-stored.png'));

        $this->assertTrue(LogoImageSignature::accepts(null));
        $this->assertTrue(LogoImageSignature::accepts(''));
        $this->assertTrue(LogoImageSignature::accepts([]));
    }

    public function test_the_failure_message_is_the_translated_key_in_both_locales(): void
    {
        $impostor = self::upload('logo.png', self::wavBytes());

        foreach (['pl', 'en'] as $locale) {
            $this->app->setLocale($locale);

            $validator = Validator::make(['logo' => $impostor], ['logo' => [new LogoImageSignature]]);

            $this->assertTrue($validator->fails());
            $this->assertSame([__('rules.logo_image.signature')], $validator->errors()->get('logo'));
            $this->assertNotSame('rules.logo_image.signature', __('rules.logo_image.signature'), "The {$locale} translation is missing.");
        }

        $this->app->setLocale('pl');
        $this->assertStringContainsString('Logo musi być plikiem SVG', __('rules.logo_image.signature'));

        $this->app->setLocale('en');
        $this->assertStringContainsString('The logo must be an SVG file', __('rules.logo_image.signature'));
    }

    public function test_validate_calls_fail_exactly_once_with_the_message_for_an_impostor_and_never_for_a_logo(): void
    {
        $messages = [];
        $fail = function (string $message) use (&$messages): void {
            $messages[] = $message;
        };

        $rule = new LogoImageSignature;
        $rule->validate('logo', self::upload('logo.png', self::pngBytes()), $fail);
        $this->assertSame([], $messages);

        $rule->validate('logo', self::upload('logo.png', self::wavBytes()), $fail);
        $this->assertSame([__('rules.logo_image.signature')], $messages);
    }

    public function test_an_uploaded_file_object_that_is_not_fake_is_judged_the_same(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'logo');
        file_put_contents($path, self::wavBytes());

        try {
            $this->assertFalse(LogoImageSignature::accepts(new UploadedFile($path, 'logo.png', 'image/png', null, true)));

            file_put_contents($path, self::pngBytes());
            $this->assertTrue(LogoImageSignature::accepts(new UploadedFile($path, 'logo.png', 'image/png', null, true)));
        } finally {
            @unlink($path);
        }
    }
}
