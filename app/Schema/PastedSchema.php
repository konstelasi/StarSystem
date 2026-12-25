<?php

namespace App\Schema;

/**
 * Picks the JSON out of an answer pasted from an AI assistant, which often
 * comes in a code block with a sentence around it. What is picked out is
 * checked like an imported file.
 */
final class PastedSchema
{
    public static function clean(string $text): string
    {
        $text = trim($text);

        // Only a fence that opens its own line, since a JSON string can't
        // hold a line break.
        if (preg_match('/^[ \t]*```[^\n]*\n(.*?)^[ \t]*```/ms', $text, $block) === 1) {
            return trim($block[1]);
        }

        $from = strpos($text, '{');
        $to = strrpos($text, '}');

        return $from !== false && $to !== false && $to > $from ? substr($text, $from, $to - $from + 1) : $text;
    }
}
