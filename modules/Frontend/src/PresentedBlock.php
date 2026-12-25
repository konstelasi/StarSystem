<?php

namespace Modules\Frontend;

use Illuminate\Support\HtmlString;
use Modules\Frontend\Blocks\NewestBlock;

/**
 * One block as a theme sees it. Its values are asked for as the fields of an
 * entry are, and it reaches nothing else of the page.
 */
final class PresentedBlock
{
    /**
     * @param  array<string, string>  $wordKeys  The key of the value that holds a link's words, by the link's key.
     * @param  bool  $leads  Whether this is the top of the page, so its title is the main heading.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly string $label,
        private readonly PresentedEntry $values,
        private readonly array $wordKeys = [],
        public readonly bool $leads = false,
    ) {}

    public function leading(): self
    {
        return new self($this->id, $this->type, $this->label, $this->values, $this->wordKeys, true);
    }

    public function has(string $key): bool
    {
        return $this->values->has($key);
    }

    public function text(string $key): string
    {
        return $this->values->text($key);
    }

    public function html(string $key): HtmlString
    {
        return $this->values->html($key);
    }

    public function raw(string $key): mixed
    {
        return $this->values->raw($key);
    }

    public function file(string $key): ?PresentedFile
    {
        return $this->values->file($key);
    }

    /**
     * @return list<PresentedFile>
     */
    public function files(string $key): array
    {
        return $this->values->files($key);
    }

    /**
     * @return list<array{key: string, label: string, type: string, value: mixed}>
     */
    public function fields(): array
    {
        return $this->values->fields();
    }

    /**
     * The address a value holds when a page may link to it, else an empty
     * string.
     */
    public function href(string $key): string
    {
        return $this->values->href($key);
    }

    /**
     * The words of a link, or its address when it has none.
     */
    public function linkText(string $key): string
    {
        $words = isset($this->wordKeys[$key]) ? $this->text($this->wordKeys[$key]) : '';

        return $words !== '' ? $words : $this->href($key);
    }

    /**
     * Whether the value is where a link's words are written, with or without
     * the link.
     */
    public function holdsLinkWords(string $key): bool
    {
        return in_array($key, $this->wordKeys, true);
    }

    /**
     * Whether the value is the words of a link that is there, so it isn't
     * printed a second time on its own.
     */
    public function isLinkText(string $key): bool
    {
        foreach ($this->wordKeys as $link => $words) {
            if ($words === $key && $this->href($link) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * The words of each value that holds some, as plain text, by its key.
     *
     * @return array<string, string>
     */
    public function words(): array
    {
        $words = [];

        foreach ($this->values->fields() as $field) {
            // The address of the list picks what is shown and is no word of the page.
            if ($this->type === NewestBlock::KEY && $field['key'] === 'list') {
                continue;
            }

            $words[$field['key']] = match ($field['type']) {
                'text', 'textarea' => PlainText::oneLine($this->text($field['key'])),
                'rich_text' => PlainText::fromHtml((string) $this->html($field['key'])),
                default => '',
            };
        }

        return array_filter($words, fn (string $text) => $text !== '');
    }
}
