<?php

namespace Modules\Frontend;

use App\Sites\CurrentSite;
use Illuminate\Support\HtmlString;

/**
 * What a page tells search engines and the apps a link is shared in. A theme
 * prints it as one line, so tags added here later reach every theme.
 *
 * It says only what the site shows anyway. An entry's author is left out,
 * because no visitor sees which account wrote it, and its dates are when it
 * was made and last saved, since nothing records when it was published.
 */
final class PageHead
{
    /** What the apps that show link previews can draw. */
    private const SHARED_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    public function __construct(
        private readonly MainAddress $address,
        private readonly FrontendSettings $settings,
        private readonly CurrentSite $site,
        private readonly SiteLogo $logo,
        private readonly SiteIcon $icon,
    ) {}

    /**
     * The `page` variable of a theme's templates.
     *
     * @param  PresentedEntry|null  $entry  The entry the page shows.
     * @param  list<PresentedEntry>  $entries  The entries a list shows.
     * @return array{title: string, description: string, url: string, head: HtmlString}
     */
    public function page(FrontendMatch $match, ?PresentedEntry $entry = null, array $entries = []): array
    {
        $site = $this->site->get()->name;

        [$heading, $description, $url] = match (true) {
            $match->kind === FrontendMatch::HOME => [$site, $this->homeDescription($entry), $this->address->to()],
            $entry !== null => [$entry->title, $entry->description(), $this->address->of($entry->url)],
            $match->kind === FrontendMatch::LIST && $match->route !== null => [$match->route->label, $this->listDescription($entries), $this->address->to($match->route->path).($match->after === null ? '' : '?after='.rawurlencode($match->after))],
            default => [(string) __('Page not found', [], $this->site->get()->locale ?: config()->string('app.locale')), '', ''],
        };

        $title = $match->kind === FrontendMatch::HOME ? $site : $heading.' | '.$site;
        // The 404 page has the icon too, as it is the same site.
        $tags = ['<title>'.e($title).'</title>', $this->icon->link()];

        if ($match->found()) {
            $picture = $this->picture($entry);

            $tags = [
                ...$tags,
                ...$this->meta('name', ['description' => $description]),
                '<link rel="canonical" href="'.e($url).'">',
                ...($this->settings->offersMarkdown() ? ['<link rel="alternate" type="text/markdown" href="'.e($this->address->markdown($url)).'">'] : []),
                ...$this->shared($match, $heading, $description, $url, $picture, $entry),
                $this->facts($match, $heading, $description, $url, $picture, $entry),
            ];
        }

        return ['title' => $title, 'description' => $description, 'url' => $url, 'head' => new HtmlString(implode("\n    ", $tags))];
    }

    /**
     * What the site's owner wrote wins over the start of the home page's
     * text, which often greets the visitor and says little.
     */
    private function homeDescription(?PresentedEntry $entry): string
    {
        foreach ([$entry?->ownDescription(), $this->settings->description(), $entry?->description()] as $text) {
            if ($text !== null && $text !== '') {
                return $text;
            }
        }

        return '';
    }

    /**
     * The titles on the page. They are the site's own words, so they are in
     * its language, which a sentence written here would not be.
     *
     * @param  list<PresentedEntry>  $entries
     */
    private function listDescription(array $entries): string
    {
        return PlainText::cut(PlainText::oneLine(implode(', ', array_map(fn (PresentedEntry $entry) => $entry->title, $entries))), 160);
    }

    /**
     * @return array{url: string, alt: string, width: int|null, height: int|null}|null
     */
    private function picture(?PresentedEntry $entry): ?array
    {
        $file = $entry?->picture();

        if ($file === null || ! in_array($file->mime, self::SHARED_TYPES, true)) {
            return null;
        }

        [$url, $width, $height] = [$file->url, $file->width, $file->height];

        // Some apps give up on a camera's full photo, so the largest copy is
        // named where the original is wider.
        if ($width !== null && $height !== null && preg_match('/(\S+) 1600w$/', $file->srcset, $copy) === 1 && $width > 1600) {
            [$url, $width, $height] = [$copy[1], 1600, (int) round($height * 1600 / $width)];
        }

        return ['url' => $this->address->of($url), 'alt' => $file->alt, 'width' => $width, 'height' => $height];
    }

    /**
     * The tags read by the apps people share links in.
     *
     * @param  array{url: string, alt: string, width: int|null, height: int|null}|null  $picture
     * @return list<string>
     */
    private function shared(FrontendMatch $match, string $title, string $description, string $url, ?array $picture, ?PresentedEntry $entry): array
    {
        $article = $this->isArticle($match, $entry);
        // Asked for as language and country, so a language alone is left out.
        $locale = str_replace('-', '_', $this->locale());

        return [
            ...$this->meta('property', [
                'og:type' => $article ? 'article' : 'website',
                'og:site_name' => $this->site->get()->name,
                'og:title' => $title,
                'og:description' => $description,
                'og:url' => $url,
                'og:locale' => preg_match('/^[a-z]{2,3}_[A-Z]{2}$/', $locale) === 1 ? $locale : '',
                'og:image' => $picture['url'] ?? '',
                'og:image:width' => (string) ($picture['width'] ?? ''),
                'og:image:height' => (string) ($picture['height'] ?? ''),
                'og:image:alt' => $picture['alt'] ?? '',
                'article:modified_time' => $article ? (string) $entry?->changedAt?->toIso8601String() : '',
            ]),
            ...$this->meta('name', ['twitter:card' => $picture === null ? 'summary' : 'summary_large_image']),
        ];
    }

    /**
     * The same facts in the vocabulary of schema.org.
     *
     * @param  array{url: string, alt: string, width: int|null, height: int|null}|null  $picture
     */
    private function facts(FrontendMatch $match, string $title, string $description, string $url, ?array $picture, ?PresentedEntry $entry): string
    {
        $home = $this->address->to();
        $site = array_filter([
            '@type' => 'WebSite',
            '@id' => $home.'#website',
            'name' => $this->site->get()->name,
            'url' => $home,
            'description' => $this->settings->description(),
            'inLanguage' => $this->locale(),
        ]);

        if ($match->kind === FrontendMatch::HOME) {
            return $this->script([$site, ...$this->organization()]);
        }

        $article = $this->isArticle($match, $entry);
        $page = array_filter([
            '@type' => match (true) {
                $article => 'Article',
                $match->kind === FrontendMatch::LIST => 'CollectionPage',
                default => 'WebPage',
            },
            $article ? 'headline' : 'name' => $title,
            'url' => $url,
            'mainEntityOfPage' => $article ? $url : null,
            'description' => $description,
            'image' => $picture['url'] ?? null,
            'dateCreated' => $entry?->createdAt->toIso8601String(),
            'dateModified' => $entry?->changedAt?->toIso8601String(),
            'inLanguage' => $this->locale(),
            'isPartOf' => ['@id' => $home.'#website'],
        ]);

        return $this->script([$site, $page, ...$this->trail($match, $title, $url)]);
    }

    /**
     * Who runs the site, when the owner has said something about it. With an
     * address it is a business people can go to.
     *
     * @return list<array<string, mixed>>
     */
    private function organization(): array
    {
        $business = $this->settings->business();
        $logo = $this->logo->file($this->site->get()->name);
        $facts = [...($logo === null ? [] : ['logo' => $this->address->of($logo->url)]), ...$business->facts()];

        if ($facts === []) {
            return [];
        }

        return [[
            '@type' => $business->address === '' ? 'Organization' : 'LocalBusiness',
            '@id' => $this->address->to().'#organization',
            'name' => $this->site->get()->name,
            'url' => $this->address->to(),
            ...$facts,
        ]];
    }

    /**
     * An entry with rich text or blocks in a model that lists its entries, newest
     * first, as a blog does. A page such as "About us" isn't one, and neither
     * is a product in a price list.
     */
    private function isArticle(FrontendMatch $match, ?PresentedEntry $entry): bool
    {
        if ($match->kind !== FrontendMatch::ENTRY || $entry === null || ! ($match->route->list ?? false) || $match->route->orderField !== null) {
            return false;
        }

        foreach ($entry->fields() as $field) {
            if (in_array($field['type'], ['rich_text', 'blocks'], true) && $entry->has($field['key'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The way from the home page to an entry through its list.
     *
     * @return list<array<string, mixed>>
     */
    private function trail(FrontendMatch $match, string $title, string $url): array
    {
        if ($match->kind !== FrontendMatch::ENTRY || $match->route === null || ! $match->route->list) {
            return [];
        }

        $steps = [
            [$this->site->get()->name, $this->address->to()],
            [$match->route->label, $this->address->to($match->route->path)],
            [$title, $url],
        ];

        return [[
            '@type' => 'BreadcrumbList',
            'itemListElement' => array_map(fn (int $at, array $step) => [
                '@type' => 'ListItem',
                'position' => $at + 1,
                'name' => $step[0],
                'item' => $step[1],
            ], array_keys($steps), $steps),
        ]];
    }

    /**
     * Written so nothing in it can end the script tag, whatever an entry says.
     *
     * @param  list<array<string, mixed>>  $graph
     */
    private function script(array $graph): string
    {
        $json = json_encode(
            ['@context' => 'https://schema.org', '@graph' => $graph],
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        );

        return '<script type="application/ld+json">'.$json.'</script>';
    }

    /**
     * @param  'name'|'property'  $attribute
     * @param  array<string, string>  $values  An empty one is left out.
     * @return list<string>
     */
    private function meta(string $attribute, array $values): array
    {
        $tags = [];

        foreach (array_filter($values, fn (string $value) => $value !== '') as $name => $value) {
            $tags[] = "<meta {$attribute}=\"{$name}\" content=\"".e($value).'">';
        }

        return $tags;
    }

    private function locale(): string
    {
        return str_replace('_', '-', $this->site->get()->locale ?: config()->string('app.locale'));
    }
}
