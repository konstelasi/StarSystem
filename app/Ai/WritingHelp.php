<?php

namespace App\Ai;

use App\Entries\HtmlCleaner;
use App\Models\SchemaField;
use Illuminate\Support\Str;

/**
 * Drafts, shortens, improves or translates the text of one field.
 *
 * It is given the text as it stands in the person's own form, so it never
 * reads an entry itself and can't send anything the person doesn't see.
 */
class WritingHelp
{
    public const TYPES = ['text', 'textarea', 'rich_text'];

    public const ACTIONS = ['draft', 'shorten', 'improve', 'translate'];

    /** What a model is asked to write rich text with. */
    public const HTML_ELEMENTS = 'p, h2, h3, strong, em, ul, ol, li, blockquote, a and table elements';

    /**
     * About as much as a model can rewrite before the request has to give up.
     */
    public const LONGEST_TEXT = 5000;

    public function __construct(
        private readonly Assistant $assistant,
        private readonly HtmlCleaner $cleaner,
    ) {}

    /**
     * @param  value-of<self::ACTIONS>  $action
     *
     * @throws AiException
     */
    public function suggest(SchemaField $field, string $modelLabel, string $action, string $text, ?string $request, ?string $language): string
    {
        $answer = $this->assistant->text(new Prompt($this->instructions($field, $action), array_filter([
            'model' => $modelLabel,
            'field' => $field->label,
            'field_help' => $field->helper,
            'text' => $text === '' ? null : $text,
            'request' => $action === 'draft' ? $request : null,
            'language' => $action === 'translate' ? $language : null,
        ], fn ($value) => $value !== null), Prompt::textSchema()));

        return match ($field->type) {
            'rich_text' => NewPictures::remove($this->cleaner->clean($answer), $text),
            'text' => Str::squish($answer),
            default => $answer,
        };
    }

    private function instructions(SchemaField $field, string $action): string
    {
        $task = match ($action) {
            'draft' => 'Write the text the person asks for in "request". If "text" is there, it is what the field holds now, so build on it. Write in the language of the request unless it names another.',
            'shorten' => 'Make "text" about half as long. Keep its language, its meaning and every fact that matters.',
            'improve' => 'Correct the spelling and grammar of "text" and make unclear sentences clear. Keep its language, meaning, tone and rough length.',
            'translate' => 'Translate "text" into the language named in "language". Make it read as if it was first written in that language. Leave names of people, places and products as they are.',
            default => throw AiException::because('AI help can\'t do that with a text.'),
        };

        $max = is_numeric($field->settings['max_length'] ?? null) ? (int) $field->settings['max_length'] : null;

        $form = match ($field->type) {
            'rich_text' => 'The text is HTML. Use only '.self::HTML_ELEMENTS.'. Keep the links and pictures that are in "text" exactly as they are, and add none.',
            'text' => 'The field holds one line, so write no line breaks'.($max === null ? '.' : " and at most {$max} characters."),
            default => 'The field holds plain text, so use no Markdown and no HTML. An empty line between paragraphs is fine.',
        };

        return 'You help a person write one field of an entry in a content management system. '.$task.' '.$form
            .' State no fact, name, number or quote that isn\'t in what you were given. Use plain words.'
            .' Put only the finished text in "text", without an introduction or remarks. If you can\'t do it, leave "text" empty.';
    }
}
