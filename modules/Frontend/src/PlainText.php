<?php

namespace Modules\Frontend;

/**
 * Text without markup, for a page's description.
 */
final class PlainText
{
    /** Tags that end a word, so two paragraphs don't run into one. */
    private const BREAKS = 'p|div|li|ul|ol|h[1-6]|blockquote|pre|table|tr|t[dh]|figure|figcaption|caption|br|hr';

    /**
     * @param  string  $html  Already cleaned by HtmlCleaner.
     */
    public static function fromHtml(string $html): string
    {
        $spaced = preg_replace('~</?(?:'.self::BREAKS.')\b[^>]*>~i', ' ', $html) ?? '';

        return self::oneLine(html_entity_decode(strip_tags($spaced), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public static function oneLine(string $text): string
    {
        return trim(preg_replace('/[\s\p{Cc}]+/u', ' ', $text) ?? '');
    }

    /**
     * At most $most characters, ending on a whole word.
     */
    public static function cut(string $text, int $most): string
    {
        if (mb_strlen($text) <= $most) {
            return $text;
        }

        $start = mb_substr($text, 0, $most);
        $space = mb_strrpos($start, ' ');

        // A language written without spaces is cut where it is.
        $start = $space === false || $space < $most / 2 ? mb_substr($start, 0, $most - 1) : mb_substr($start, 0, $space);

        return (preg_replace('/[\s\p{P}]+$/u', '', $start) ?? $start).'…';
    }
}
