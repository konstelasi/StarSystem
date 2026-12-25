<?php

namespace App\Import\WordPress;

use App\Frontend\HtmlCleaner;
use Closure;

/**
 * Turns the content WordPress stored into HTML that can be saved, and says
 * what couldn't be carried over. The result has been through the same
 * sanitiser the public pages use.
 */
final class ContentConverter
{
    /** Elements that already make a block of their own, so no paragraph goes round them. */
    private const BLOCKS = 'address|article|aside|blockquote|details|div|dl|fieldset|figure|figcaption|footer|form|h[1-6]|header|hr|iframe|li|main|nav|ol|p|pre|script|section|style|table|tbody|td|tfoot|th|thead|tr|ul';

    public function __construct(private readonly HtmlCleaner $cleaner) {}

    /**
     * @param  Closure(string): ?string  $copyOf  The address of our copy of a file, given its old address.
     * @return array{html: string, notes: list<string>}
     */
    public function convert(string $raw, Closure $copyOf, string $oldHost = '', bool $elementor = false): array
    {
        $notes = $this->notes($raw, $elementor);
        $html = $this->captions($raw);
        $html = preg_replace('/\[embed[^\]]*\]\s*(https?:\/\/[^\s\[\]"<>]+)\s*\[\/embed\]/i', '<a href="$1">$1</a>', $html) ?? $html;

        if (preg_match_all('/\[([a-z][a-z0-9_-]+)(?=[\s\/\]])[^\]\n]*\]/i', $html, $found)) {
            $names = array_slice(array_values(array_unique($found[1])), 0, 20);
            $notes[] = 'Shortcodes kept as text: '.implode(', ', $names).'.';
        }

        // Content from the block editor already has its paragraphs.
        if (! str_contains($raw, '<!-- wp:')) {
            $html = $this->paragraphs($html);
        }

        $html = $this->rewrite($html, $copyOf);
        $html = $this->cleaner->clean($html);

        if ($oldHost !== '' && preg_match('/\bsrc="(?:https?:)?\/\/'.preg_quote($oldHost, '/').'[\/:"]/i', $html)) {
            $notes[] = 'Some images still point to the old site.';
        }

        return ['html' => trim($html), 'notes' => $notes];
    }

    /**
     * @return list<string>
     */
    private function notes(string $raw, bool $elementor): array
    {
        $notes = [];

        if ($elementor) {
            $notes[] = 'Built with Elementor. The layout is not imported, only the text WordPress saved.';
        }

        if (str_contains($raw, '[et_pb_')) {
            $notes[] = 'Built with the Divi builder. Its layout tags were kept as text.';
        }

        if (str_contains($raw, '[vc_')) {
            $notes[] = 'Built with WPBakery. Its layout tags were kept as text.';
        }

        if (stripos($raw, '<iframe') !== false) {
            $notes[] = 'Embedded frames such as videos were removed.';
        }

        if (preg_match('/<(script|style|form)\b/i', $raw)) {
            $notes[] = 'Scripts, styles or forms were removed.';
        }

        if (mb_strlen($raw) > 1_000_000) {
            $notes[] = 'The content was too long and the end of it was cut off.';
        }

        return $notes;
    }

    private function captions(string $html): string
    {
        return preg_replace_callback(
            '/\[caption[^\]]*\](.*?)\[\/caption\]/is',
            function (array $match) {
                if (! preg_match('/^\s*((?:<a\b[^>]*>\s*)?<img\b[^>]*>(?:\s*<\/a>)?)(.*)$/is', $match[1], $parts)) {
                    return $match[1];
                }

                return '<figure>'.$parts[1].'<figcaption>'.trim($parts[2]).'</figcaption></figure>';
            },
            $html,
        ) ?? $html;
    }

    /**
     * The classic editor stores a blank line between paragraphs and leaves
     * the tags out, so they are put back.
     */
    private function paragraphs(string $html): string
    {
        $kept = [];
        $html = preg_replace_callback('/<pre\b.*?<\/pre>/is', function (array $match) use (&$kept) {
            $key = '<pre data-kept="'.count($kept).'"></pre>';
            $kept[$key] = $match[0];

            return "\n\n{$key}\n\n";
        }, str_replace("\r", '', $html)) ?? $html;

        $blocks = [];

        foreach (preg_split('/\n\s*\n/', $html) ?: [] as $block) {
            $block = trim($block);

            if ($block === '') {
                continue;
            }

            $blocks[] = preg_match('/^<\/?(?:'.self::BLOCKS.')\b/i', $block) ? $block : '<p>'.str_replace("\n", "<br>\n", $block).'</p>';
        }

        return strtr(implode("\n", $blocks), $kept);
    }

    /**
     * @param  Closure(string): ?string  $copyOf
     */
    private function rewrite(string $html, Closure $copyOf): string
    {
        return preg_replace_callback(
            '/\b(src|href)\s*=\s*(["\'])(.*?)\2/is',
            function (array $match) use ($copyOf) {
                $copy = $copyOf(html_entity_decode($match[3], ENT_QUOTES | ENT_HTML5));

                return $copy === null ? $match[0] : $match[1].'="'.htmlspecialchars($copy, ENT_QUOTES).'"';
            },
            $html,
        ) ?? $html;
    }
}
