<?php

declare(strict_types=1);

namespace App\Support\Media;

use App\Rules\LogoImageSignature;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use League\Flysystem\FilesystemException;
use RuntimeException;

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
     * The largest logo upload, in kilobytes (1 KB = 1024 bytes, Laravel's `max:` unit). The single
     * source of truth: the four logo FileUploads pass it to `->maxSize()` (client side) and
     * {@see self::assertAcceptable()} enforces it on the server, so the two can never drift.
     */
    public const MAX_KILOBYTES = 1024;

    /**
     * Reject a file that is too big, or that is neither an SVG nor a real PNG / WebP / JPEG, BEFORE
     * anything is stored.
     *
     * Size is judged first: it is a cheap metadata read (the header is never opened for an oversized
     * file), and "too big" is the more actionable message when a file is both too big and wrong-typed.
     * A file of exactly MAX_KILOBYTES * 1024 bytes passes, as with Laravel's `max:`.
     *
     * @param  string  $statePath  the field's state path (e.g. `data.appearance.header_logo`); the error lands on it
     *
     * @throws ValidationException
     */
    public function assertAcceptable(UploadedFile $file, string $statePath): void
    {
        // A Livewire temp upload is read back from disk: if it was purged (24 h) or the disk hiccups,
        // getSize() throws. Fail closed with a field error instead of a 500.
        try {
            $size = $file->getSize();
        } catch (FilesystemException|RuntimeException) {
            throw ValidationException::withMessages([
                $statePath => __('rules.logo_image.unreadable'),
            ]);
        }

        if ($size > self::MAX_KILOBYTES * 1024) {
            throw ValidationException::withMessages([
                $statePath => __('rules.logo_image.max_size', ['max' => self::maxSizeLabel()]),
            ]);
        }

        if (! LogoImageSignature::accepts($file)) {
            throw ValidationException::withMessages([
                $statePath => __('rules.logo_image.signature'),
            ]);
        }
    }

    /**
     * A limit as shown to a user ("1 MB"; "1536 KB" when it is not a whole number of megabytes).
     * Defaults to the logo limit.
     */
    public static function maxSizeLabel(int $kilobytes = self::MAX_KILOBYTES): string
    {
        return $kilobytes % 1024 === 0
            ? ($kilobytes / 1024).' MB'
            : $kilobytes.' KB';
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
