<?php

namespace App\Ai;

use App\Blocks\BlockField;
use App\Blocks\BlockList;
use App\Blocks\BlocksRule;
use App\Blocks\BlockType;
use App\Blocks\BlockTypeRegistry;
use App\Entries\HtmlCleaner;
use App\Models\SchemaField;
use App\Sites\CurrentSite;
use Illuminate\Support\Str;

/**
 * Proposes the blocks of an empty page from what a person says it is about.
 *
 * Only texts are asked for. The model has seen no picture, so the person
 * chooses those. Each block and value in the answer is checked against the
 * types that may be added to the field on this site, and nothing is saved here.
 */
class PageSuggester
{
    private const MOST_BLOCKS = 12;

    private const LONGEST_LINE = 255;

    public function __construct(
        private readonly Assistant $assistant,
        private readonly BlockTypeRegistry $types,
        private readonly CurrentSite $site,
        private readonly HtmlCleaner $cleaner,
    ) {}

    /**
     * @param  SchemaField  $field  A blocks field.
     * @return list<array{type: string, data: array<string, string>}>
     *
     * @throws AiException
     */
    public function suggest(SchemaField $field, string $modelLabel, string $request): array
    {
        $offered = $this->offered($field);

        if ($offered === []) {
            throw AiException::because('None of the blocks on this page hold text.');
        }

        $answer = $this->assistant->ask(new Prompt($this->instructions(), [
            'model' => $modelLabel,
            'field' => $field->label,
            'request' => $request,
            'blocks' => array_values(array_map($this->describe(...), $offered)),
        ], $this->schema()));

        $blocks = [];

        foreach (is_array($answer['blocks'] ?? null) ? $answer['blocks'] : [] as $raw) {
            $block = is_array($raw) ? $this->block($raw, $offered, $request) : null;

            if ($block !== null) {
                $blocks[] = $block;
            }
        }

        if ($blocks === []) {
            throw AiException::because('The answer held nothing that fits this page. Try again with a few more words.');
        }

        // A field with a lower limit than this would refuse the save.
        $most = (int) ($field->settings['max'] ?? BlocksRule::MOST_BLOCKS);

        return array_slice($blocks, 0, min(self::MOST_BLOCKS, max(1, $most)));
    }

    /**
     * The types that may be added to this field on this site, may be proposed
     * and have a text to write.
     *
     * @return array<string, BlockType>
     */
    private function offered(SchemaField $field): array
    {
        $allowed = array_filter((array) ($field->settings['allowed'] ?? []), is_string(...));

        return array_filter(
            $this->types->offered($this->site->get()),
            fn (BlockType $type) => $type->suggested() && ($allowed === [] || in_array($type->key(), $allowed, true)) && $this->texts($type) !== [],
        );
    }

    /**
     * @return array<string, BlockField> By key.
     */
    private function texts(BlockType $type): array
    {
        $texts = [];

        foreach ($type->fields() as $value) {
            if (in_array($value->type, BlockList::WORDS, true)) {
                $texts[$value->key] = $value;
            }
        }

        return $texts;
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(BlockType $type): array
    {
        return [
            'type' => $type->key(),
            'description' => $type->description(),
            'values' => array_values(array_map(fn (BlockField $value) => [
                'value' => $value->key,
                'label' => $value->label,
                'required' => $value->required,
                'html' => $value->type === 'rich_text',
                'max_length' => $this->maxLength($value),
            ], $this->texts($type))),
        ];
    }

    /**
     * One proposed block with what is usable of it, or null when that is no
     * text at all.
     *
     * @param  array<array-key, mixed>  $raw
     * @param  array<string, BlockType>  $offered
     * @return array{type: string, data: array<string, string>}|null
     */
    private function block(array $raw, array $offered, string $request): ?array
    {
        $type = is_string($raw['type'] ?? null) ? ($offered[$raw['type']] ?? null) : null;

        if ($type === null) {
            return null;
        }

        $values = $this->texts($type);
        $data = [];

        foreach (is_array($raw['texts'] ?? null) ? $raw['texts'] : [] as $pair) {
            if (! is_array($pair) || ! is_string($pair['value'] ?? null) || ! is_string($pair['text'] ?? null)) {
                continue;
            }

            $value = $values[$pair['value']] ?? null;
            $text = $value === null ? '' : $this->text($value, $pair['text'], $request);

            if ($text !== '') {
                $data[$pair['value']] ??= $text;
            }
        }

        return $data === [] ? null : ['type' => $type->key(), 'data' => $data];
    }

    /**
     * Cut to the length the value allows, or the save would be refused.
     */
    private function text(BlockField $value, string $text, string $request): string
    {
        $max = $this->maxLength($value);

        return match ($value->type) {
            'rich_text' => $this->html($text, $request),
            'text' => trim(mb_substr(Str::squish($text), 0, min(self::LONGEST_LINE, $max ?? self::LONGEST_LINE))),
            default => trim(mb_substr(trim($text), 0, $max)),
        };
    }

    private function maxLength(BlockField $value): ?int
    {
        $max = $value->settings['max_length'] ?? null;

        return is_numeric($max) ? (int) $max : null;
    }

    /**
     * Cleaned, without pictures, and with no link but to an address the person
     * wrote, so nothing in the answer can lead a visitor somewhere else.
     */
    private function html(string $html, string $request): string
    {
        $html = NewPictures::remove($this->cleaner->clean($html));
        $addresses = $this->addresses($request);
        $open = [];

        // A link that goes keeps its words.
        $html = (string) preg_replace_callback('~<a\b[^>]*>|</a>~i', function (array $tag) use (&$open, $addresses) {
            if ($tag[0][1] === '/') {
                return array_pop($open) === true ? $tag[0] : '';
            }

            $href = preg_match('/\shref="([^"]*)"/i', $tag[0], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5) : '';
            $keep = in_array(rtrim($href, '/'), $addresses, true);
            $open[] = $keep;

            return $keep ? $tag[0] : '';
        }, $html);

        $words = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5);

        return preg_match('/[^\s\p{Z}]/u', $words) === 1 ? trim($html) : '';
    }

    /**
     * The http and https addresses written in a text, without a last slash.
     *
     * @return list<string>
     */
    private function addresses(string $text): array
    {
        preg_match_all('~https?://[^\s<>"]+~i', $text, $found);
        $addresses = [];

        foreach ($found[0] as $address) {
            // A full stop or bracket after an address is often the sentence's.
            $addresses[] = rtrim($address, '/');
            $addresses[] = rtrim(rtrim($address, '.,;:!?)\']'), '/');
        }

        return $addresses;
    }

    private function instructions(): string
    {
        return 'You propose the blocks of one empty page in a content management system. "request" says in the person\'s own words what the page is about. '
            .'"blocks" lists the types of block there are, each with the texts it holds. Propose 3 to 8 blocks in a sensible order, and write their texts in the language of the request. '
            .'State no fact, name, number or quote that isn\'t in the request. Leave a text empty when only the person can say it. Use plain words. '
            .'Use only the listed types and values. A value with a "max_length" holds at most that many characters. A value marked "html" is HTML, with only '.WritingHelp::HTML_ELEMENTS.', and with links only to addresses written in the request. '
            .'Every other text is plain, with no Markdown and no HTML.';
    }

    /**
     * The names of types and values are plain strings, checked when the answer
     * is read, because providers differ in what schemas they take.
     *
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        $text = ['type' => 'string'];

        return Prompt::object([
            'blocks' => ['type' => 'array', 'items' => Prompt::object([
                'type' => $text,
                'texts' => ['type' => 'array', 'items' => Prompt::object(['value' => $text, 'text' => $text])],
            ])],
        ]);
    }
}
