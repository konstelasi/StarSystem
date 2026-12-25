<?php

namespace Modules\Frontend\Start;

use App\Ai\AiException;
use App\Ai\PageSuggester;
use App\Blocks\BlockField;
use App\Blocks\BlockList;
use App\Blocks\BlockType;
use App\Blocks\BlockTypeRegistry;
use App\Models\SchemaField;
use App\Models\SchemaModel;
use App\Sites\CurrentSite;
use Illuminate\Support\Str;

/**
 * Writes the blocks of one proposed page, as the entry form's AI help would,
 * from the person's words about the business. Nothing is saved.
 */
final class PageWriter
{
    /** As many characters as the entry form's AI help takes. */
    private const LONGEST_REQUEST = 2000;

    /** A quote nobody gave would be a made-up review. */
    private const LEFT_OUT = ['quote'];

    public function __construct(
        private readonly PageSuggester $suggester,
        private readonly BlockTypeRegistry $types,
        private readonly CurrentSite $site,
        private readonly OwnFacts $facts,
    ) {}

    /**
     * @param  bool  $live  Whether the page is online, so a gap in it would be read by visitors.
     * @return array{blocks: list<array{type: string, data: array<string, string>}>, read: list<array{label: string, lines: list<string>}>, gaps: bool}
     *
     * @throws AiException
     */
    public function write(SchemaModel $model, SchemaField $body, string $about, string $title, string $purpose, bool $live): array
    {
        $types = $this->savable($body);

        if ($types === []) {
            throw AiException::because('None of the blocks on this page can be written without a picture.');
        }

        // A copy of the field, so only blocks that can be saved as they come are asked for.
        $field = clone $body;
        $field->settings = [...(array) $body->settings, 'allowed' => array_keys($types)];

        $said = "{$about}\n{$title}";
        $blocks = [];
        $read = [];
        $gaps = false;
        $dropped = false;

        foreach ($this->suggester->suggest($field, $model->label, $this->request($about, $title, $purpose, $live)) as $block) {
            $type = $types[$block['type']] ?? null;

            if ($type === null) {
                continue;
            }

            $data = [];
            $lines = [];
            // A link needs an address, which only the person can choose, and its
            // words show nothing without one.
            $linkWords = array_filter(array_map(fn (BlockField $value) => $value->linkText, $type->fields()));

            foreach ($type->fields() as $value) {
                if (in_array($value->key, $linkWords, true)) {
                    continue;
                }

                $text = $this->own($value, $block['data'][$value->key] ?? '', $said);

                // Visitors read this page as soon as it is saved, so no gap may stand in it.
                // Asked before the cut, which could take the gap and leave half a sentence.
                if ($live && $this->facts->hasGap($text)) {
                    $dropped = true;

                    continue;
                }

                $text = $this->fit($value, $text);

                if ($text === '') {
                    continue;
                }

                $data[$value->key] = $text;
                $gaps = $gaps || $this->facts->hasGap($text);
                array_push($lines, ...$this->lines($text, $value->type === 'rich_text'));
            }

            // One without a value it can't do without would refuse the whole save.
            if ($data !== [] && array_diff($this->required($type), array_keys($data)) === []) {
                $blocks[] = ['type' => $type->key(), 'data' => $data];
                $read[] = ['label' => $type->label(), 'lines' => $lines];
            }
        }

        if ($blocks === []) {
            throw AiException::because($dropped
                ? 'Every part of the answer needed a figure or an address you did not give. Add it to the description, or write the home page yourself.'
                : 'The answer held nothing that fits this page. Try again.');
        }

        return ['blocks' => $blocks, 'read' => $read, 'gaps' => $gaps];
    }

    /**
     * The types of the field that need nothing but words. A picture can only
     * be chosen by the person, in the entry's own form.
     *
     * @return array<string, BlockType> By key.
     */
    private function savable(SchemaField $body): array
    {
        $allowed = array_filter((array) ($body->settings['allowed'] ?? []), is_string(...));

        return array_filter(
            $this->types->offered($this->site->get()),
            fn (BlockType $type) => $type->suggested()
                && ! in_array($type->key(), self::LEFT_OUT, true)
                && ($allowed === [] || in_array($type->key(), $allowed, true))
                && $this->wordsOnly($type),
        );
    }

    /**
     * Whether it holds words, and needs nothing else.
     */
    private function wordsOnly(BlockType $type): bool
    {
        $words = array_map(fn (BlockField $value) => $value->key, array_filter($type->fields(), $this->words(...)));

        return $words !== [] && array_diff($this->required($type), $words) === [];
    }

    /**
     * @return list<string> The keys of the values a block can't do without.
     */
    private function required(BlockType $type): array
    {
        return array_values(array_map(fn (BlockField $value) => $value->key, array_filter($type->fields(), fn (BlockField $value) => $value->required)));
    }

    private function words(BlockField $value): bool
    {
        return in_array($value->type, BlockList::WORDS, true);
    }

    /**
     * A suggested text without the figures and addresses nobody gave.
     */
    private function own(BlockField $value, string $text, string $said): string
    {
        if ($text === '') {
            return '';
        }

        return $value->type === 'rich_text' ? $this->facts->keepInHtml($text, $said) : $this->facts->keep($text, $said);
    }

    /**
     * No longer than its value takes, which a gap in place of a figure can
     * make it.
     */
    private function fit(BlockField $value, string $text): string
    {
        if ($value->type === 'rich_text') {
            return $text;
        }

        $max = $value->settings['max_length'] ?? null;

        return $this->facts->dropCutGap(mb_substr($text, 0, is_numeric($max) ? (int) $max : ($value->type === 'text' ? 255 : null)));
    }

    /**
     * The words of one value as plain lines, to be read before saving.
     *
     * @return list<string>
     */
    private function lines(string $text, bool $rich): array
    {
        if ($rich) {
            $ended = (string) preg_replace('~</(?:p|li|h[1-6]|blockquote|pre|tr|ul|ol)>|<br\b[^>]*>~i', "$0\n", $text);
            $text = html_entity_decode(strip_tags($ended), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return array_values(array_filter(array_map(Str::squish(...), explode("\n", $text)), fn (string $line) => $line !== ''));
    }

    /**
     * The person's words come last and whole. The purpose is a model's guess,
     * so it is named as one, and it is what a long request can lose.
     */
    private function request(string $about, string $title, string $purpose, bool $live): string
    {
        $start = "Write the page \"{$title}\" of this business's website. ";
        $rules = 'State no fact, phone number, address, email, price, opening hour, name or figure that isn\'t in the words at the end. '
            .($live
                ? 'Leave out what is missing, because this page goes online as soon as it is saved.'
                : 'Where the page needs one, leave a gap such as [Add your phone number], starting with Add, or with Isi in Indonesian.');
        $before = "\n\nWhat the page is for, as a guess that is no source of facts: ";
        $words = "\n\nThe words of the person, the only source of facts:\n{$about}";
        $room = max(0, self::LONGEST_REQUEST - mb_strlen($start.$rules.$before.$words));
        $guess = $purpose === '' || $room === 0 ? '' : $before.mb_substr($purpose, 0, $room);

        return mb_substr($start.$rules.$guess.$words, 0, self::LONGEST_REQUEST);
    }
}
