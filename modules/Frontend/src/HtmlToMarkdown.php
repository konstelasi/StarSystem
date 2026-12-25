<?php

namespace Modules\Frontend;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Rewrites rich text as Markdown. It is given what HtmlCleaner lets through,
 * so scripts are gone and every link has a harmless scheme.
 */
final class HtmlToMarkdown
{
    private const BLOCKS = ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'blockquote', 'pre', 'table', 'figure', 'figcaption', 'hr'];

    public function __construct(private readonly MainAddress $address) {}

    /**
     * @param  string  $html  Already cleaned by HtmlCleaner.
     */
    public function convert(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        $document = new DOMDocument;
        // The parser reads bytes as Latin-1 unless told otherwise.
        $document->loadHTML('<?xml encoding="UTF-8"><html><body>'.$html.'</body></html>', LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        $body = $document->getElementsByTagName('body')->item(0);

        return $body === null ? '' : $this->blocks($body);
    }

    private function blocks(DOMNode $parent, string $gap = "\n\n"): string
    {
        $blocks = [];
        $line = '';

        foreach ($parent->childNodes as $node) {
            if (! $node instanceof DOMElement || ! in_array($node->nodeName, self::BLOCKS, true)) {
                $line .= $this->inline($node);

                continue;
            }

            array_push($blocks, $this->paragraph($line), $this->block($node));
            $line = '';
        }

        $blocks[] = $this->paragraph($line);

        return implode($gap, array_filter($blocks, fn (string $block) => $block !== ''));
    }

    private function block(DOMElement $node): string
    {
        return match ($node->nodeName) {
            'p' => $this->paragraph($this->inside($node)),
            // The page's title is the only first-level heading.
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6' => $this->heading($node),
            'ul', 'ol' => $this->list($node),
            'blockquote' => $this->quote($node),
            'pre' => Markdown::codeBlock(trim($node->textContent, "\r\n")),
            'table' => $this->table($node),
            'hr' => '---',
            default => $this->blocks($node),
        };
    }

    private function heading(DOMElement $node): string
    {
        $text = $this->oneLine($this->inside($node));

        return $text === '' ? '' : str_repeat('#', max(2, (int) $node->nodeName[1])).' '.$text;
    }

    private function quote(DOMElement $node): string
    {
        $text = $this->blocks($node);

        return $text === '' ? '' : implode("\n", array_map(fn (string $line) => rtrim('> '.$line), explode("\n", $text)));
    }

    private function list(DOMElement $node): string
    {
        $number = $node->nodeName === 'ol' ? max(0, (int) ($node->getAttribute('start') ?: 1)) : null;
        $items = [];

        foreach ($node->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            // Some editors put a nested list beside its item, not in it.
            if ($child->nodeName !== 'li') {
                $items[] = $this->indent($this->block($child), '    ', '    ');

                continue;
            }

            $marker = $number === null ? '- ' : $number++.'. ';
            $paragraphs = 0;

            foreach ($child->childNodes as $part) {
                $paragraphs += $part->nodeName === 'p' ? 1 : 0;
            }

            $items[] = $this->indent($this->blocks($child, $paragraphs > 1 ? "\n\n" : "\n"), $marker, str_repeat(' ', strlen($marker)));
        }

        return implode("\n", array_filter($items, fn (string $item) => trim($item) !== ''));
    }

    private function indent(string $text, string $first, string $rest): string
    {
        $lines = explode("\n", $text);

        return rtrim($first.implode("\n", array_map(fn (string $line, int $at) => $at === 0 || $line === '' ? $line : $rest.$line, $lines, array_keys($lines))));
    }

    private function table(DOMElement $table): string
    {
        $rows = [];
        $caption = '';
        $headed = false;

        foreach ($table->getElementsByTagName('caption') as $node) {
            $caption = $this->paragraph($this->inside($node));

            break;
        }

        foreach ($table->getElementsByTagName('tr') as $row) {
            $cells = [];

            foreach ($row->childNodes as $cell) {
                if ($cell instanceof DOMElement && in_array($cell->nodeName, ['td', 'th'], true)) {
                    $headed = $headed || ($rows === [] && $cell->nodeName === 'th');
                    $cells[] = str_replace('|', '\\|', $this->oneLine($this->inside($cell)));
                    // A cell over several columns leaves the others empty.
                    array_push($cells, ...array_fill(0, min(50, max(1, (int) $cell->getAttribute('colspan'))) - 1, ''));
                }
            }

            if ($cells !== []) {
                $rows[] = $cells;
            }
        }

        if ($rows === []) {
            return $caption;
        }

        $columns = max(array_map(count(...), $rows));
        $line = fn (array $cells) => '| '.implode(' | ', array_pad($cells, $columns, '')).' |';
        $head = $headed ? array_shift($rows) : [];

        return ltrim($caption."\n\n".implode("\n", [
            $line($head),
            $line(array_fill(0, $columns, '---')),
            ...array_map($line, $rows),
        ]));
    }

    /**
     * Everything in a node on one run of text. A line break is a "\n".
     */
    private function inside(DOMNode $parent): string
    {
        $text = '';

        foreach ($parent->childNodes as $node) {
            $text .= $this->inline($node);
        }

        return $text;
    }

    private function inline(DOMNode $node): string
    {
        if ($node instanceof DOMText) {
            return Markdown::inline(preg_replace('/\s+/u', ' ', $node->data) ?? '');
        }

        if (! $node instanceof DOMElement) {
            return '';
        }

        return match ($node->nodeName) {
            'br' => "\n",
            'strong', 'b' => $this->wrap($node, '**'),
            'em', 'i' => $this->wrap($node, '*'),
            's', 'del' => $this->wrap($node, '~~'),
            // Without them 10 to the power of 2 would read as 102.
            'sup', 'sub' => "<{$node->nodeName}>".$this->inside($node)."</{$node->nodeName}>",
            'code' => Markdown::codeSpan($node->textContent),
            'a' => $this->link($node),
            'img' => $node->getAttribute('src') === '' ? '' : Markdown::image($node->getAttribute('alt'), $this->address->of($node->getAttribute('src'))),
            // A block where only a line fits, such as a list in a table cell.
            default => in_array($node->nodeName, ['li', ...self::BLOCKS], true) ? ' '.$this->inside($node).' ' : $this->inside($node),
        };
    }

    private function link(DOMElement $node): string
    {
        $text = $this->oneLine($this->inside($node));
        $url = $node->getAttribute('href');

        // An address within the page leads nowhere in Markdown.
        if ($url === '' || str_starts_with($url, '#')) {
            return $text;
        }

        $url = $this->address->of($url);

        return Markdown::link($text === '' ? Markdown::inline($url) : $text, $url);
    }

    /**
     * The marks have to touch the text, so a space at either end goes outside.
     */
    private function wrap(DOMElement $node, string $mark): string
    {
        $text = $this->inside($node);
        $inner = trim($text);

        if ($inner === '') {
            return $text;
        }

        $start = strlen($text) - strlen(ltrim($text));

        return substr($text, 0, $start).$mark.$inner.$mark.substr($text, $start + strlen($inner));
    }

    private function paragraph(string $text): string
    {
        $lines = array_map(fn (string $line) => Markdown::lineStart($this->oneLine($line)), explode("\n", trim($text)));

        // Two spaces at the end keep a line break.
        return implode("  \n", array_filter($lines, fn (string $line) => $line !== ''));
    }

    private function oneLine(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    }
}
