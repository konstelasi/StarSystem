<?php

namespace Modules\Frontend\Start;

use App\Sites\CurrentSite;

/**
 * Takes out of a suggested text the figures, email addresses and web addresses
 * the person didn't write, and leaves a gap in square brackets where each was.
 * A request to a model can't promise this, and a made-up phone number or price
 * would cost the owner customers. The visitor check finds the gaps.
 *
 * Numbers written out in words get past it, as do names, so a person still has
 * to read the text.
 */
final class OwnFacts
{
    /** What the visitor check reads as a gap still to fill. */
    private const GAP = '~\[\s*(?:your|insert|add|nama|isi|masukkan)(?!\p{L})~iu';

    /** Digits with single separators between them, such as a phone number or a price. */
    private const RUN = '~\d+(?:[.,:/ -]\d+)*~';

    public function __construct(private readonly CurrentSite $site) {}

    /**
     * @param  string  $said  What the person wrote.
     */
    public function keep(string $text, string $said): string
    {
        $words = $this->site->get()->locale === 'id'
            ? ['email' => '[Isi alamat email]', 'web' => '[Isi alamat web]', 'number' => '[Isi angka]']
            : ['email' => '[Add your email address]', 'web' => '[Add a web address]', 'number' => '[Add a number]'];
        $written = fn (array $found, string $gap) => mb_stripos($said, $found[0]) !== false ? $found[0] : $gap;

        $text = (string) preg_replace_callback('~[\w.+-]+@[\w-]+(?:\.[\w-]+)+~u', fn (array $found) => $written($found, $words['email']), $text);

        // "https://www.example.com/" and "example.com" are the same address to a
        // person. It is looked for whole, so "example.co" doesn't pass as the
        // start of "example.co.id".
        $address = function (array $found) use ($said, $words): string {
            $plain = rtrim((string) preg_replace('~\A(?:https?://)?(?:www\.)?~i', '', $found[0]), '/');
            $given = $plain !== '' && preg_match('~(?<![\w.@-])(?:www\.)?'.preg_quote($plain, '~').'(?![\w-]|\.\w)~iu', $said) === 1;

            return $given ? $found[0] : $words['web'];
        };
        $text = (string) preg_replace_callback('~(?:https?://|www\.)[^\s<>"\[\]]*[^\s<>"\[\].,;:!?)\']~iu', $address, $text);
        // One without "https://" or "www." is known by its ending. Only common
        // endings count, so "bread.Come" isn't one.
        $text = (string) preg_replace_callback('~(?<![\w.@/-])(?:[a-z0-9][a-z0-9-]*\.)+(?:com|net|org|info|biz|shop|store|online|site|app|io|co|id)(?![\w-])(?:/[^\s<>"\[\]]*[^\s<>"\[\].,;:!?)\'])?~iu', $address, $text);
        $known = array_flip($this->figures($said));

        // A long number can be grouped another way than the person did. Seven
        // digits at least, so a price or a year can't match by accident.
        $joined = fn (string $run): string => ltrim((string) preg_replace('~\D~', '', $run), '0');
        preg_match_all(self::RUN, $said, $runs);
        $whole = array_flip(array_filter(array_map($joined, $runs[0]), fn (string $run) => strlen($run) >= 7));

        // A whole run such as a phone number goes at once.
        return (string) preg_replace_callback(self::RUN, function (array $found) use ($known, $whole, $joined, $words) {
            if (isset($whole[$joined($found[0])])) {
                return $found[0];
            }

            foreach ($this->figures($found[0]) as $figure) {
                if (! isset($known[$figure])) {
                    return $words['number'];
                }
            }

            return $found[0];
        }, $text);
    }

    /**
     * The same for rich text, whose tags and link addresses stay as they are.
     *
     * @param  string  $html  As the cleaner wrote it.
     */
    public function keepInHtml(string $html, string $said): string
    {
        $parts = preg_split('~(<[^>]*>)~', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];

        foreach ($parts as $i => $part) {
            if ($i % 2 === 1 || $part === '') {
                continue;
            }

            // The cleaner writes characters such as "@" and "+" as entities.
            $words = html_entity_decode($part, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $kept = $this->keep($words, $said);

            if ($kept !== $words) {
                $parts[$i] = htmlspecialchars($kept, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        return implode('', $parts);
    }

    /**
     * A cut can leave a gap without its closing bracket, which the visitor
     * check can't find.
     */
    public function dropCutGap(string $text): string
    {
        return trim((string) preg_replace('~\[[^\[\]]*\z~u', '', $text));
    }

    public function hasGap(string $text): bool
    {
        return preg_match(self::GAP, $text) === 1;
    }

    /**
     * The numbers in a text, without leading zeros. A time on the hour is its
     * hour, so "8.00" isn't new beside "8".
     *
     * @return list<string>
     */
    private function figures(string $text): array
    {
        preg_match_all('~\d+~', (string) preg_replace('~(?<![\d.,:])(\d{1,2})[.:]00(?![\d.,:]*\d)~', '$1', $text), $found);

        return array_map(fn (string $figure) => ltrim($figure, '0'), $found[0]);
    }
}
