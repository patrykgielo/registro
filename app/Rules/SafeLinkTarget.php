<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\Cms\LinkTarget;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Validates a CMS link field (button URL in hero / cta / cta_banner blocks).
 *
 * Replaces Filament's `->url()`, which both adds an absolute-URL-only rule and
 * switches the input to `type="url"`, so the browser itself rejects a path like
 * `/wypozyczalnia` before the form is even submitted. The grammar lives in
 * {@see LinkTarget}, shared with the renderers.
 *
 * Empty values pass: pair with `->required()` where a link is mandatory.
 */
class SafeLinkTarget implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_string($value)) {
            $fail(__('rules.link_target.invalid'));

            return;
        }

        if (LinkTarget::isTooLong($value)) {
            $fail(__('rules.link_target.too_long', ['max' => LinkTarget::MAX_LENGTH]));

            return;
        }

        if (! LinkTarget::isSafe($value)) {
            $fail(__('rules.link_target.invalid'));
        }
    }
}
