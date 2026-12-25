<?php

namespace App\Ai;

/**
 * Takes out of suggested rich text every picture that wasn't in the original.
 * Text hidden in an entry could ask for one whose address carries the rest of
 * the entry to another site as soon as a browser loads it.
 */
final class NewPictures
{
    /**
     * @param  string  $html  As the cleaner wrote it, so every tag is in one regular form.
     * @param  string  $original  The text the pictures may come from. Empty when there is none.
     */
    public static function remove(string $html, string $original = ''): string
    {
        return (string) preg_replace_callback('/<img\b[^>]*>/i', function (array $tag) use ($original) {
            $src = preg_match('/\ssrc="([^"]*)"/i', $tag[0], $match) === 1 ? $match[1] : '';

            return $src !== '' && (str_contains($original, $src) || str_contains($original, html_entity_decode($src, ENT_QUOTES | ENT_HTML5)))
                ? $tag[0]
                : '';
        }, $html);
    }
}
