<?php

declare(strict_types=1);

namespace App\Support\Cms;

use Illuminate\Support\Str;

/**
 * Readable text of an editor's HTML, for places that cannot show markup: cards, meta descriptions, summaries.
 *
 * The result is decoded text, not safe HTML ("&lt;script&gt;" comes back as "<script>"), so print it escaped.
 */
final class PlainText
{
    private const SEPARATING_TAGS = 'p|div|h[1-6]|ul|ol|li|dl|dt|dd|br|hr|img|blockquote|pre|table|caption|tr|td|th|section|article|figure|figcaption|details|summary';

    /** Null when nothing readable is left. The limit counts characters, before the "...". */
    public static function fromHtml(?string $html, ?int $limit = null): ?string
    {
        $html = (string) $html;

        // The body of a script or style is code, not text. An unclosed one runs to the end, as in a browser;
        // without that branch the pattern rescans the whole rest of the text for every opening tag.
        $html = preg_replace('#<(script|style)(?=[\s/>])[^<>]*+>.*?(?:</\1\s*+>|\z)#is', ' ', $html) ?? $html;

        // A "<" that cannot open a tag ("<100 kg") is text, but strip_tags() would cut from it to the next ">".
        $html = preg_replace('~<(?![a-z/!?])~i', '&lt;', $html) ?? $html;

        // Keeps neighbouring blocks apart without splitting a word that is only partly bold.
        $html = preg_replace('~<(?=/?(?:'.self::SEPARATING_TAGS.')\b)~i', ' <', $html) ?? $html;

        // Tags first, entities second: decoding "&lt;100 kg" earlier would turn it into a tag.
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = Str::trim((string) preg_replace('/\s+/u', ' ', $text));

        if ($text === '') {
            return null;
        }

        return $limit === null ? $text : Str::limit($text, $limit);
    }
}
