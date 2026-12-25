<?php

namespace Modules\Frontend;

/**
 * Writes pieces of Markdown from values a person typed, so that what they
 * typed is read as text and never as formatting, a link or HTML.
 */
final class Markdown
{
    /**
     * One line of plain text, safe anywhere in a paragraph.
     */
    public static function text(string $text): string
    {
        return self::lineStart(self::inline(PlainText::oneLine($text)));
    }

    /**
     * Plain text with its line breaks and paragraphs kept.
     */
    public static function paragraphs(string $text): string
    {
        $paragraphs = preg_split('/\R\s*\R/u', trim($text)) ?: [];

        return implode("\n\n", array_filter(array_map(
            fn (string $paragraph) => implode("  \n", array_filter(array_map(self::text(...), preg_split('/\R/u', $paragraph) ?: []), fn (string $line) => $line !== '')),
            $paragraphs,
        ), fn (string $paragraph) => $paragraph !== ''));
    }

    /**
     * Escapes what would format text in the middle of a line. An underscore
     * inside a word formats nothing and stays readable.
     */
    public static function inline(string $text): string
    {
        return preg_replace('/[\\\\`*\[\]<]|&(?=#?\w+;)|(?<![\p{L}\p{N}])_|_(?![\p{L}\p{N}])|~(?=~)|(?<=~)~/u', '\\\\$0', $text) ?? '';
    }

    /**
     * Escapes what would turn a line into a heading, a list, a quote, a rule
     * or a table.
     */
    public static function lineStart(string $line): string
    {
        return preg_replace(['/^(#{1,6}|[-+]|>)(?=\s|$)/', '/^(\d{1,9})([.)])(?=\s|$)/', '/^>/', '/^(?=[-=|: ]+$)/', '/^~~~/'], ['\\\\$1', '$1\\\\$2', '\\>', '\\', '\\~~~'], $line) ?? '';
    }

    /**
     * @param  string  $label  Markdown already.
     */
    public static function link(string $label, string $url): string
    {
        return '['.$label.']('.self::url($url).')';
    }

    public static function image(string $alt, string $url): string
    {
        return '!['.self::inline(PlainText::oneLine($alt)).']('.self::url($url).')';
    }

    /**
     * A short piece of code inside a line.
     */
    public static function codeSpan(string $code): string
    {
        $code = PlainText::oneLine($code);

        if ($code === '') {
            return '';
        }

        $fence = str_repeat('`', self::longestRun($code) + 1);
        $space = str_starts_with($code, '`') || str_ends_with($code, '`') ? ' ' : '';

        return $fence.$space.$code.$space.$fence;
    }

    /**
     * Code on lines of its own, in a fence longer than any it contains.
     */
    public static function codeBlock(string $code, string $language = ''): string
    {
        $fence = str_repeat('`', max(3, self::longestRun($code) + 1));

        return $fence.$language."\n".rtrim(str_replace("\r\n", "\n", $code))."\n".$fence;
    }

    /**
     * An address with everything encoded that would end it.
     */
    private static function url(string $url): string
    {
        return preg_replace_callback('/[\s\p{Cc}()<>\\\\"]/u', fn (array $found) => rawurlencode($found[0]), trim($url)) ?? '';
    }

    private static function longestRun(string $code): int
    {
        preg_match_all('/`+/', $code, $runs);

        return max([0, ...array_map(strlen(...), $runs[0])]);
    }
}
