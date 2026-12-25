<?php

namespace Modules\Frontend;

use App\Sites\CurrentSite;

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
        $lines = array_map(fn (PresentedEntry $entry) => '- '
            .Markdown::link(Markdown::inline(PlainText::oneLine($entry->title)), $this->address->markdown($entry->url))
            .', '.$entry->created(), $entries);

        $more = $this->address->markdown($this->address->to($route->path)).'?after='.rawurlencode((string) $next);

        return [
            '# '.Markdown::text($route->label),
            implode("\n", $lines),
            $next === null ? '' : Markdown::link(Markdown::inline($this->word('Older')), $more),
        ];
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
            default => Markdown::inline(PlainText::oneLine($entry->text($key))),
        };

        return match (true) {
            $value === '' => '',
            // Rich text is the page itself, so it stands without its label, as in the theme.
            $type === 'rich_text' || $label === null => $value,
            in_array($type, ['textarea', 'code', 'file', 'relation'], true) => $label."\n\n".$value,
            default => $label.': '.$value,
        };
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
     * Only a web address becomes a link, as in the theme.
     */
    private function link(string $url): string
    {
        $text = Markdown::inline(PlainText::oneLine($url));

        return preg_match('~^https?://~i', $url) === 1 ? Markdown::link($text, $url) : $text;
    }
}
