<?php

namespace Modules\Frontend;

use App\Schema\FieldTypes\Core\UrlType;
use App\Sites\CurrentSite;
use Modules\Frontend\Blocks\NewestBlock;
use Modules\Frontend\Blocks\NewestEntries;

/**
 * A public page as plain Markdown, which AI assistants read more reliably
 * than a themed page. It is made from the data a theme receives, so it can't
 * show more than the page does.
 */
final class MarkdownPage
{
    public function __construct(
        private readonly MainAddress $address,
        private readonly HtmlToMarkdown $html,
        private readonly FrontendSettings $settings,
        private readonly CurrentSite $site,
        private readonly NewestEntries $newest,
    ) {}

    /**
     * @param  PresentedEntry|null  $entry  The entry the page shows.
     * @param  list<PresentedEntry>  $entries  The entries a list shows.
     */
    public function write(FrontendMatch $match, ?PresentedEntry $entry = null, array $entries = []): string
    {
        $parts = match (true) {
            $entry !== null => ['# '.Markdown::text($entry->title), ...$this->fields($entry)],
            $match->kind === FrontendMatch::LIST && $match->route !== null => $this->list($match->route, $entries, $match->next),
            default => $this->emptyHome($match->routes),
        };

        return implode("\n\n", array_filter($parts, fn (string $part) => $part !== ''))."\n";
    }

    /**
     * @param  list<PresentedEntry>  $entries
     * @return list<string>
     */
    private function list(FrontendRoute $route, array $entries, ?string $next): array
    {
        $more = $this->address->markdown($this->address->to($route->path)).'?after='.rawurlencode((string) $next);

        return [
            '# '.Markdown::text($route->label),
            $this->lines($entries),
            $next === null ? '' : Markdown::link(Markdown::inline($this->word($route->orderField === null ? 'Older' : 'More')), $more),
        ];
    }

    /**
     * @param  list<PresentedEntry>  $entries
     */
    private function lines(array $entries): string
    {
        return implode("\n", array_map(function (PresentedEntry $entry) {
            $date = $entry->listedDate();

            return '- '.Markdown::link(Markdown::inline(PlainText::oneLine($entry->title)), $this->address->markdown($entry->url))
                .($date === '' ? '' : ', '.$date);
        }, $entries));
    }

    /**
     * The home page of a site that has named no entry for it.
     *
     * @param  list<FrontendRoute>  $routes
     * @return list<string>
     */
    private function emptyHome(array $routes): array
    {
        $lists = array_filter($routes, fn (FrontendRoute $route) => $route->list && ! $route->isRoot());

        return [
            '# '.Markdown::text($this->site->get()->name),
            Markdown::text($this->settings->description()),
            implode("\n", array_map(fn (FrontendRoute $route) => '- '
                .Markdown::link(Markdown::inline(PlainText::oneLine($route->label)), $this->address->markdown($this->address->to($route->path))), $lists)),
        ];
    }

    /**
     * One of the fixed words of public pages, in the site's language.
     */
    private function word(string $text): string
    {
        return (string) __($text, [], $this->site->get()->locale ?: config()->string('app.locale'));
    }

    /**
     * @return list<string>
     */
    private function fields(PresentedEntry $entry): array
    {
        $parts = [];

        foreach ($entry->fields() as $field) {
            if ($entry->has($field['key'])) {
                $parts[] = $this->field($entry, $field['key'], $field['type'], $field['part'] === null ? '**'.Markdown::inline(PlainText::oneLine($field['label'])).'**' : null);
            }
        }

        return $parts;
    }

    /**
     * @param  string|null  $label  Markdown already. Null for a part of the page that needs none, as in the theme.
     */
    private function field(PresentedEntry $entry, string $key, string $type, ?string $label): string
    {
        $value = match ($type) {
            'rich_text' => $this->html->convert((string) $entry->html($key)),
            'textarea' => Markdown::paragraphs($entry->text($key)),
            'code' => Markdown::codeBlock($entry->text($key)),
            'file' => implode("\n", array_map($this->file(...), $entry->files($key))),
            'relation' => implode("\n", array_map($this->related(...), $entry->links($key))),
            // The time is given with its zone, since a reader far away has another.
            'datetime' => Markdown::inline($entry->date($key, $entry->dateOnly($key) ? 'j F Y' : 'j F Y, H:i T')),
            'checkbox' => Markdown::inline($this->word('Yes')),
            'url' => $this->link($entry->text($key)),
            'blocks' => implode("\n\n", array_filter(array_map($this->block(...), $entry->blocks($key)), fn (string $block) => $block !== '')),
            default => Markdown::inline(PlainText::oneLine($entry->text($key))),
        };

        return match (true) {
            $value === '' => '',
            // Rich text and blocks are the page itself, so they stand without a label, as in the theme.
            $type === 'rich_text', $type === 'blocks', $label === null => $value,
            in_array($type, ['textarea', 'code', 'file', 'relation'], true) => $label."\n\n".$value,
            default => $label.': '.$value,
        };
    }

    private function block(PresentedBlock $block): string
    {
        if ($block->type === 'quote') {
            return $this->quote($block);
        }

        if ($block->type === NewestBlock::KEY) {
            return $this->newest($block);
        }

        if ($block->type === 'picture' || $block->type === 'gallery') {
            return $this->pictures($block);
        }

        $parts = [];

        foreach ($block->fields() as $field) {
            $key = $field['key'];

            if (! $block->has($key) || $block->isLinkText($key) || ($block->type === 'picture_text' && $key === 'side')) {
                continue;
            }

            // The page draws no button without words, so no link stands here either.
            if ($field['type'] === 'url' && $block->type === 'hero' && ! $block->has('button_text')) {
                continue;
            }

            $parts[] = match (true) {
                $field['type'] === 'url' && $block->href($key) !== '' => $this->link($block->href($key), $block->linkText($key)),
                $field['type'] === 'text' && ($key === 'title' || ($block->type === 'question' && $key === 'question')) => '## '.Markdown::inline(PlainText::oneLine($block->text($key))),
                $field['type'] === 'rich_text' => $this->html->convert((string) $block->html($key)),
                $field['type'] === 'textarea' => Markdown::paragraphs($block->text($key)),
                $field['type'] === 'file' => implode("\n", array_map($this->file(...), $block->files($key))),
                default => '**'.Markdown::inline(PlainText::oneLine($field['label'])).'**: '.Markdown::inline(PlainText::oneLine($block->text($key))),
            };
        }

        return implode("\n\n", array_filter($parts, fn (string $part) => $part !== ''));
    }

    /**
     * The entries the page links to, in place of the values that pick them.
     */
    private function newest(PresentedBlock $block): string
    {
        $entries = $this->newest->of($block->text('list'), NewestBlock::count($block));

        if ($entries === []) {
            return '';
        }

        $title = PlainText::oneLine($block->text('title'));

        return ($title === '' ? '' : '## '.Markdown::inline($title)."\n\n").$this->lines($entries);
    }

    /**
     * A Picture or a Gallery, with its caption under it as on the page. With
     * no picture left the page draws nothing, and so nothing is written here.
     */
    private function pictures(PresentedBlock $block): string
    {
        $pictures = array_filter($block->files($block->type === 'gallery' ? 'pictures' : 'picture'), fn (PresentedFile $file) => $file->isImage);

        if ($pictures === []) {
            return '';
        }

        $list = implode("\n", array_map($this->file(...), $pictures));

        return $block->has('caption') ? $list."\n\n".Markdown::text($block->text('caption')) : $list;
    }

    private function quote(PresentedBlock $block): string
    {
        $words = Markdown::paragraphs($block->text('text'));
        $name = implode(', ', array_filter([$block->text('name'), $block->text('about')], fn (string $part) => $part !== ''));

        if ($words === '') {
            return '';
        }

        return preg_replace('/^/m', '> ', $words).($name === '' ? '' : "\n\n".Markdown::text($name));
    }

    private function file(PresentedFile $file): string
    {
        $url = $this->address->of($file->url);

        return '- '.($file->isImage
            ? Markdown::image($file->alt, $url)
            : Markdown::link(Markdown::inline(PlainText::oneLine($file->name)), $url));
    }

    private function related(PresentedLink $link): string
    {
        $title = Markdown::inline(PlainText::oneLine($link->title));

        return '- '.($link->url === null ? $title : Markdown::link($title, $this->address->of($link->url)));
    }

    /**
     * Only a web address or a path on this site becomes a link, as in the
     * theme. A path is written as a full address.
     */
    private function link(string $url, ?string $words = null): string
    {
        $text = Markdown::inline(PlainText::oneLine($words ?? $url));

        return UrlType::isLink($url) ? Markdown::link($text, $this->address->of($url)) : $text;
    }
}
