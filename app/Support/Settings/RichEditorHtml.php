<?php

declare(strict_types=1);

namespace App\Support\Settings;

/**
 * HTML handed to a RichEditor. Text directly under the document is not a valid editor document, and
 * only some libxml versions add the missing paragraph themselves.
 */
final class RichEditorHtml
{
    /** Wraps text that has no block element in a paragraph; anything else is returned unchanged. */
    public static function withBlocks(mixed $value): mixed
    {
        if (! is_string($value) || trim($value) === '') {
            return $value;
        }

        return preg_match('~<(?:p|h[1-6]|ul|ol|blockquote|pre|div|table|hr)[\s/>]~i', $value) === 1
            ? $value
            : "<p>{$value}</p>";
    }
}
