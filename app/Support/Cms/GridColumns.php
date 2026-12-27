<?php

declare(strict_types=1);

namespace App\Support\Cms;

/**
 * One definition of "how many columns did the admin pick" for every CMS grid block.
 *
 * The panel stores the Select's option key, and PHP turns the numeric keys '2' / '3' / '4' into
 * ints when it builds the options array — so the saved value can be `4`, `'4'` or missing
 * (data older than the field). A view that compares against strings silently falls through to
 * its default for the int. Every consumer goes through here and gets one of three strings.
 */
final class GridColumns
{
    public const DEFAULT = '3';

    public const ALLOWED = ['2', '3', '4'];

    /**
     * @return '2'|'3'|'4' anything that is not one of those (null, '', 7, arrays, 'abc') becomes '3'
     */
    public static function normalize(mixed $value): string
    {
        if (is_int($value)) {
            $value = (string) $value;
        } elseif (is_string($value)) {
            $value = trim($value);
        } else {
            return self::DEFAULT;
        }

        return in_array($value, self::ALLOWED, true) ? $value : self::DEFAULT;
    }
}
