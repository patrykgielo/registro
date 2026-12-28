<?php

declare(strict_types=1);

namespace App\Support\Inquiries;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

/**
 * Bot filter for the public inquiry form: a field people do not see, and the time between the page
 * being rendered and the form being sent.
 *
 * The render time travels encrypted, so it cannot be made up. It has no upper age: a page left
 * open or served from a cache stays valid.
 */
final class InquiryFormGuard
{
    public const HONEYPOT = 'contact_confirm_url';

    public const TOKEN = 'form_token';

    public const MIN_SECONDS = 3;

    private const PREFIX = 'inquiry-form:';

    public function token(): string
    {
        return Crypt::encryptString(self::PREFIX.now()->timestamp);
    }

    /**
     * True only for what a person cannot do. A missing or unreadable token is not one of those
     * cases: it is answered by validation, so that a person is never dropped silently.
     */
    public function isAutomated(Request $request): bool
    {
        if ($request->filled(self::HONEYPOT)) {
            return true;
        }

        $renderedAt = $this->renderedAt($request->input(self::TOKEN));

        return $renderedAt !== null && now()->timestamp - $renderedAt < self::MIN_SECONDS;
    }

    public function renderedAt(mixed $token): ?int
    {
        if (! is_string($token) || $token === '') {
            return null;
        }

        try {
            $value = Crypt::decryptString($token);
        } catch (DecryptException) {
            return null;
        }

        return str_starts_with($value, self::PREFIX)
            ? (int) substr($value, strlen(self::PREFIX))
            : null;
    }
}
