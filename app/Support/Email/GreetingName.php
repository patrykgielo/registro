<?php

declare(strict_types=1);

namespace App\Support\Email;

use App\Models\User;

/**
 * A name somebody typed in, for a message to an address nobody has confirmed. Such a message goes out under the
 * company's name, so the name must not carry a link or a phone number to a stranger, and the caller may allow only a few words.
 */
final class GreetingName
{
    private const MAX_LENGTH = 60;

    /**
     * Whether the address is the one this person has already proved to be theirs. Registration confirms no address,
     * so this is true only for accounts made by the company or by the installation.
     */
    public static function isConfirmedAddressOf(?User $user, string $address): bool
    {
        return $user?->hasVerifiedEmail() === true
            && mb_strtolower(trim($address)) === mb_strtolower($user->email);
    }

    /** Letters, marks, spaces, apostrophe and hyphen only; a greeting without a name when nothing readable is left. */
    public static function forUnverifiedAddress(string $name, ?string $language, ?int $maxWords = null, ?string $fallback = null): string
    {
        $name = (string) preg_replace('/[^\p{L}\p{M} \'’-]+/u', ' ', $name);
        $words = array_slice(preg_split('/ +/', $name, flags: PREG_SPLIT_NO_EMPTY) ?: [], 0, $maxWords);
        $name = trim(mb_substr(implode(' ', $words), 0, self::MAX_LENGTH));

        return preg_match('/\p{L}/u', $name) === 1
            ? $name
            : $fallback ?? __('account.email_change.fallback_name', [], $language);
    }
}
