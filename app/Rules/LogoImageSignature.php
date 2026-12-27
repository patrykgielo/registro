<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\Media\RasterImageSignature;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * A logo upload must be an SVG (sanitised later by SvgLogoSanitizer) or a PNG / WebP / JPEG whose
 * CONTENT says so (magic bytes), whatever its name or declared type.
 *
 * Only a freshly uploaded file is judged. A string (the path of a logo that is already stored) and an
 * empty value pass untouched, so re-saving a form that still holds the existing logo is never blocked.
 *
 * Not attached to the logo FileUploads: their pages never validate the schema, so a rule there would
 * never run. The decision is `accepts()`, called by LogoUploadStorer (see ValidatesLogoUploads).
 */
class LogoImageSignature implements ValidationRule
{
    public const SVG_MIME_TYPE = 'image/svg+xml';

    /**
     * Whether a pending upload is acceptable as a logo. Non-uploads (stored paths, null) are accepted.
     */
    public static function accepts(mixed $value): bool
    {
        if (! $value instanceof UploadedFile) {
            return true;
        }

        if ($value->getMimeType() === self::SVG_MIME_TYPE) {
            return true;
        }

        return RasterImageSignature::detect($value->getRealPath() ?: null) !== null;
    }

    /**
     * @param  \Closure(string, ?string=): \Illuminate\Translation\PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::accepts($value)) {
            $fail(__('rules.logo_image.signature'));
        }
    }
}
