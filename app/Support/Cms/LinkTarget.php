<?php

declare(strict_types=1);

namespace App\Support\Cms;

/**
 * One definition of "a safe place for a CMS link to point at".
 *
 * Used twice: by the `SafeLinkTarget` validation rule when an admin saves a
 * block (reject early) and by the Blade renderers (neutralise anything that
 * predates the validation: imports, old rows, hand-edited data). The two
 * must never disagree, hence one class and no framework dependencies.
 *
 * Accepted (after trimming, no whitespace or control character anywhere
 * inside, at most MAX_LENGTH bytes):
 *  1. a site-relative path: starts with "/" but not "//" or "/\"
 *     (those are protocol-relative, i.e. an off-site host);
 *  2. an absolute http:// or https:// URL with a host (IDN, non-ASCII path and
 *     underscores allowed) and without "user@" in the authority
 *     ("https://good.pl@evil.pl" lands on evil.pl);
 *  3. an in-page anchor "#id" (ASCII identifier characters only);
 *  4. "mailto:" + a valid e-mail (optional "?subject=..."; "mailto:?body=x" has no
 *     recipient and is rejected);
 *  5. "tel:" + a phone number WITHOUT spaces ("tel:+48 123 456 789" is rejected: a space
 *     inside a link is never safe to normalise, and the field's helper text says so).
 * Everything else (javascript:, data:, vbscript:, file:, a bare "example.com"
 * or "wypozyczalnia") is rejected: a bare word is ambiguous against the
 * current page.
 */
final class LinkTarget
{
    public const MAX_LENGTH = 2048;

    private const FALLBACK = '#';

    public static function isSafe(?string $value): bool
    {
        return self::normalise($value) !== null;
    }

    /**
     * The value to put in an href: the (trimmed) value when safe, "#" otherwise.
     */
    public static function href(?string $value): string
    {
        return self::normalise($value) ?? self::FALLBACK;
    }

    /**
     * Whether the value failed only because it is longer than MAX_LENGTH
     * (lets the rule give a more precise message).
     */
    public static function isTooLong(?string $value): bool
    {
        return is_string($value) && strlen(trim($value)) > self::MAX_LENGTH;
    }

    private static function normalise(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        if ($value === '' || strlen($value) > self::MAX_LENGTH) {
            return null;
        }

        // Any whitespace or control character inside closes `java\tscript:` and
        // `java\nscript:`, which browsers normalise back into `javascript:`.
        // A non-UTF-8 value makes preg_match return false: not safe either.
        if (preg_match('/[\x00-\x20\x7F]|[\p{Z}\p{C}]/u', $value) !== 0) {
            return null;
        }

        return self::matchesGrammar($value) ? $value : null;
    }

    private static function matchesGrammar(string $value): bool
    {
        return match (true) {
            str_starts_with($value, '/') => self::isRelativePath($value),
            str_starts_with($value, '#') => preg_match('/^#[A-Za-z0-9_\-:.]+$/', $value) === 1,
            preg_match('/^https?:\/\//i', $value) === 1 => self::isAbsoluteHttpUrl($value),
            preg_match('/^mailto:/i', $value) === 1 => self::isMailto($value),
            preg_match('/^tel:/i', $value) === 1 => preg_match('/^tel:\+?[0-9][0-9().\-]{2,29}$/i', $value) === 1,
            default => false,
        };
    }

    private static function isRelativePath(string $value): bool
    {
        // "/" alone is the home page; "//host" and "/\host" are protocol-relative.
        return ! isset($value[1]) || ($value[1] !== '/' && $value[1] !== '\\');
    }

    private static function isAbsoluteHttpUrl(string $value): bool
    {
        // The authority is everything between "://" and the first "/", "?" or "#".
        $authority = (string) preg_replace('/^https?:\/\/([^\/?#]*).*$/is', '$1', $value);

        if ($authority === '' || str_contains($authority, '@') || str_contains($authority, '\\')) {
            return false;
        }

        // Unicode-tolerant on purpose (FILTER_VALIDATE_URL rejects IDN hosts, non-ASCII paths and
        // underscores in hosts, which Laravel's own `url` rule - the one this replaced - accepted).
        // Whitespace and control characters are already excluded; here the authority must be a
        // non-empty host (a name or a bracketed IPv6 literal) with an optional numeric port.
        return preg_match('/^(\[[0-9A-Fa-f:.]+\]|[^\s:\[\]<>"\'`{}|^%]+)(:[0-9]{1,5})?$/u', $authority) === 1;
    }

    private static function isMailto(string $value): bool
    {
        $rest = substr($value, strlen('mailto:'));
        [$address, $query] = array_pad(explode('?', $rest, 2), 2, null);

        if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        return $query === null
            || preg_match('/^subject=[A-Za-z0-9%._~+\-]*$/', $query) === 1;
    }
}
