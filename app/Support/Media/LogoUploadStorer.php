<?php

declare(strict_types=1);

namespace App\Support\Media;

use App\Rules\LogoImageSignature;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * The one check -> store -> sanitise sequence for a logo upload (DesignHub, SystemSettings header
 * and footer logo). Each field's `saveUploadedFileUsing` is a single call to {@see self::store()}.
 *
 * Resolve it from the container. The SVG sanitiser is resolved from the container at call time (not
 * injected), so page tests that swap the `SvgLogoSanitizer` binding keep proving each field goes
 * through it.
 */
class LogoUploadStorer
{
    public const DIRECTORY = 'settings/logos';

    public const DISK = 'public';

    /**
     * Reject a file that is neither an SVG nor a real PNG / WebP / JPEG, BEFORE anything is stored.
     *
     * @param  string  $statePath  the field's state path (e.g. `data.appearance.header_logo`); the error lands on it
     *
     * @throws ValidationException
     */
    public function assertAcceptable(UploadedFile $file, string $statePath): void
    {
        if (! LogoImageSignature::accepts($file)) {
            throw ValidationException::withMessages([
                $statePath => __('rules.logo_image.signature'),
            ]);
        }
    }

    /**
     * @param  string  $statePath  the field's state path, used to key a rejection to the field
     * @return string the stored path on the public disk
     *
     * @throws ValidationException not a supported image
     * @throws \Exception an SVG the sanitiser refuses (the stored copy is deleted first)
     */
    public function store(UploadedFile $file, string $statePath): string
    {
        $this->assertAcceptable($file, $statePath);

        $path = $file->storePublicly(self::DIRECTORY, self::DISK);

        // Sanitise SVG to prevent XSS: nothing unsanitised stays publicly reachable.
        if ($file->getMimeType() === LogoImageSignature::SVG_MIME_TYPE) {
            app(SvgLogoSanitizer::class)->sanitizeStoredFile($path);
        }

        return $path;
    }
}
