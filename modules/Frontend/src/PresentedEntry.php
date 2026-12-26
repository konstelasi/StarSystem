<?php

namespace Modules\Frontend;

use App\Entries\HtmlCleaner;
use App\Schema\FieldTypes\Core\UrlType;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\HtmlString;
use Modules\Frontend\Blocks\NewestBlock;
use Throwable;

/**
 * An entry as a theme sees it. A theme gets plain values and these few
 * methods and never reaches the database or the rest of the application,
 * so what a theme can do stays small and a template can be swapped for
 * another engine's later.
 *
 * Fields are asked for by key, the name the builder gave them. Print text
 * with {{ }}, which escapes it. html() is for the one case where markup is
 * wanted, and what it returns is safe to print with {!! !!}.
 */
final class PresentedEntry
{
    /** The longest description, in characters. Search engines show about this much. */
    private const MOST_DESCRIPTION = 160;

    /**
     * How much of a rich text is read for a description or a picture, in
     * characters. It is cleaned first, which takes time on a whole book.
     */
    private const READ_AT_START = 8000;

    /** The kinds of picture recognised in rich text, by the end of their address. */
    private const PICTURES = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];

    /**
     * @param  array<string, array{label: string, type: string, value: mixed, labels: array<string, string>, date_only?: bool, text?: ?string}>  $fields  Every field of the model by key, in order. $labels maps a choice field's stored value to the label to show, and $text is what a module's field type shows.
     * @param  list<string>  $leave  Keys that fields() leaves out, because the page shows them itself.
     * @param  array<string, PresentedFile>  $files  The files the entry names, by lowercase uuid.
     * @param  array<string, list<PresentedLink>>  $links  The entries each relation field links to, by field key.
     * @param  CarbonImmutable|null  $changedAt  When it was last saved, or null when that isn't known.
     * @param  string|null  $describedBy  The key of the field chosen to describe the entry.
     * @param  string|null  $picturedBy  The key of the file field chosen to hold its picture.
     * @param  array<string, list<PresentedBlock>>  $blocks  The blocks each blocks field shows, by field key.
     * @param  string|null  $orderedBy  The key of the field its list is put in order by, or null when that list is newest first.
     */
    public function __construct(
        public readonly int $id,
        public readonly string $url,
        public readonly string $title,
        public readonly CarbonImmutable $createdAt,
        private readonly array $fields,
        private readonly HtmlCleaner $cleaner,
        private readonly array $leave = [],
        private readonly array $files = [],
        private readonly array $links = [],
        private readonly string $locale = 'en',
        private readonly string $timezone = 'UTC',
        public readonly ?CarbonImmutable $changedAt = null,
        private readonly ?string $describedBy = null,
        private readonly ?string $picturedBy = null,
        private readonly array $blocks = [],
        private readonly ?string $orderedBy = null,
    ) {}

    /**
     * One or two sentences about the entry, as plain text. It is what the
     * chosen field says, else the start of the entry's first long text.
     */
    public function description(): string
    {
        $chosen = $this->ownDescription();

        if ($chosen !== '') {
            return $chosen;
        }

        foreach ($this->fields as $key => $field) {
            $text = match ($field['type']) {
                'textarea', 'rich_text' => $this->plain($key),
                'blocks' => $this->firstWords($key),
                default => '',
            };

            if ($text !== '') {
                return PlainText::cut($text, self::MOST_DESCRIPTION);
            }
        }

        return '';
    }

    /**
     * What the field chosen for the description says, or an empty string.
     */
    public function ownDescription(): string
    {
        return $this->describedBy === null ? '' : PlainText::cut($this->plain($this->describedBy), self::MOST_DESCRIPTION);
    }

    /**
     * The picture that stands for the entry, such as in a shared link. It is
     * the one in the chosen field, else the first picture in any file field,
     * else the first in a block, else the first in the start of a text in the
     * blocks or of its rich text.
     */
    public function picture(): ?PresentedFile
    {
        foreach ([$this->picturedBy, ...array_keys($this->fields)] as $key) {
            foreach ($key === null ? [] : $this->files((string) $key) as $file) {
                if ($file->isImage) {
                    return $file;
                }
            }
        }

        foreach (array_keys($this->fields) as $key) {
            foreach ($this->blocks((string) $key) as $block) {
                foreach ($block->fields() as $field) {
                    foreach ($field['type'] === 'file' ? $block->files($field['key']) : [] as $file) {
                        if ($file->isImage) {
                            return $file;
                        }
                    }
                }
            }
        }

        foreach (array_keys($this->fields) as $key) {
            foreach ($this->blocks((string) $key) as $block) {
                foreach ($block->fields() as $field) {
                    $picture = $field['type'] === 'rich_text' ? $this->pictureInText($block->raw($field['key'])) : null;

                    if ($picture !== null) {
                        return $picture;
                    }
                }
            }
        }

        foreach ($this->fields as $key => $field) {
            $picture = $field['type'] === 'rich_text' ? $this->pictureInText($this->raw($key)) : null;

            if ($picture !== null) {
                return $picture;
            }
        }

        return null;
    }

    private function pictureInText(mixed $value): ?PresentedFile
    {
        if (preg_match('/<img\b[^>]*>/', $this->cleanStart($value), $tag) !== 1 || preg_match('/\bsrc="([^"]+)"/', $tag[0], $src) !== 1) {
            return null;
        }

        $url = html_entity_decode($src[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $name = basename((string) parse_url($url, PHP_URL_PATH));
        $mime = self::PICTURES[strtolower(pathinfo($name, PATHINFO_EXTENSION))] ?? null;
        $alt = preg_match('/\balt="([^"]*)"/', $tag[0], $found) === 1 ? html_entity_decode($found[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';

        return $mime === null ? null : new PresentedFile($url, rawurldecode($name), $mime, $alt);
    }

    /**
     * The value as it is stored, for a theme that needs its shape.
     */
    public function raw(string $key): mixed
    {
        return $this->fields[$key]['value'] ?? null;
    }

    /**
     * Whether the field has something to show. A checkbox has it only when
     * it is ticked, and a number of 0 still has it.
     */
    public function has(string $key): bool
    {
        $value = $this->raw($key);

        if ($value === null || $value === '' || $value === []) {
            return false;
        }

        // Blocks that nothing can show leave the field with nothing to show.
        if (($this->fields[$key]['type'] ?? '') === 'blocks') {
            return $this->blocks($key) !== [];
        }

        return ($this->fields[$key]['type'] ?? '') === 'checkbox' ? filter_var($value, FILTER_VALIDATE_BOOL) : true;
    }

    /**
     * The address the field holds when a page may link to it, else an empty
     * string.
     */
    public function href(string $key): string
    {
        $address = $this->raw($key);

        return is_string($address) && UrlType::isLink($address) ? $address : '';
    }

    /**
     * The value as plain text, or an empty string. A choice shows its label,
     * several values are joined with commas, a file or a linked entry shows
     * its name, and blocks show their words. Print it with {{ }}.
     */
    public function text(string $key): string
    {
        $field = $this->fields[$key] ?? null;

        if ($field === null || $field['value'] === null) {
            return '';
        }

        if (isset($field['text'])) {
            return $field['text'];
        }

        if ($field['type'] === 'file') {
            return implode(', ', array_map(fn (PresentedFile $file) => $file->name, $this->files($key)));
        }

        if ($field['type'] === 'blocks') {
            return implode(' ', array_merge([], ...array_map(fn (PresentedBlock $block) => array_values($block->words()), $this->blocks($key))));
        }

        if ($field['type'] === 'relation') {
            return implode(', ', array_map(fn (PresentedLink $link) => $link->title, $this->links($key)));
        }

        $parts = [];

        foreach (is_array($field['value']) ? $field['value'] : [$field['value']] as $item) {
            if (is_scalar($item)) {
                $parts[] = $field['labels'][(string) $item] ?? (string) $item;
            }
        }

        return implode(', ', $parts);
    }

    /**
     * Rich text with scripts and other unsafe markup removed, or the finished
     * blocks. For any other type it is the text, escaped.
     *
     * @param  bool  $leads  Pass leads() when the page prints no title of its own, so the first hero's is the main heading.
     */
    public function html(string $key, bool $leads = false): HtmlString
    {
        if (($this->fields[$key]['type'] ?? '') === 'blocks') {
            $blocks = $this->blocks($key);

            // Only the field that leads, so a page never has two main headings.
            if ($leads && $key === $this->leadingKey()) {
                $blocks[0] = $blocks[0]->leading();
            }

            return app(BlockRenderer::class)->html($blocks);
        }

        if (($this->fields[$key]['type'] ?? '') === 'rich_text') {
            $value = $this->raw($key);

            return new HtmlString(is_string($value) ? $this->cleaner->clean($value) : '');
        }

        return new HtmlString(e($this->text($key)));
    }

    /**
     * The blocks of a blocks field, in order. A block whose type nothing
     * defines is left out.
     *
     * @return list<PresentedBlock>
     */
    public function blocks(string $key): array
    {
        return $this->blocks[$key] ?? [];
    }

    /**
     * Whether the page starts with a hero, whose title is then its main
     * heading, so a theme doesn't print the entry's title above it.
     */
    public function leads(): bool
    {
        return $this->leadingKey() !== null;
    }

    /**
     * A date or datetime field written out with the given PHP date format,
     * in the site's language and time zone. A date with no time is the same
     * day everywhere. Empty when the field has no date.
     */
    public function date(string $key, string $format = 'j F Y'): string
    {
        $value = $this->raw($key);

        if ($value instanceof DateTimeInterface) {
            $date = CarbonImmutable::instance($value);
        } elseif (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value)) {
            try {
                $date = CarbonImmutable::parse($value, 'UTC');
            } catch (Throwable) {
                return '';
            }
        } else {
            return '';
        }

        return $this->write($this->dateOnly($key) ? $date : $date->setTimezone($this->timezone), $format);
    }

    /**
     * Whether the date in the field has no time of day.
     */
    public function dateOnly(string $key): bool
    {
        $value = $this->raw($key);

        return ($this->fields[$key]['date_only'] ?? false) || (is_string($value) && strlen($value) <= 10);
    }

    /**
     * The day the entry was made, written like date().
     */
    public function created(string $format = 'j F Y'): string
    {
        return $this->write($this->createdAt->setTimezone($this->timezone), $format);
    }

    /**
     * The date a list shows beside the entry, written like date(). It is the
     * day the entry was made in a list that is newest first, and the date in
     * the field in a list ordered by a date. Any other order has none, and
     * gives an empty string.
     *
     * @param  string|null  $format  Null writes the day, and the time too when the date in the field has one.
     */
    public function listedDate(?string $format = null): string
    {
        if ($this->orderedBy === null) {
            return $this->created($format ?? 'j F Y');
        }

        if (($this->fields[$this->orderedBy]['type'] ?? '') !== 'datetime') {
            return '';
        }

        return $this->date($this->orderedBy, $format ?? ($this->dateOnly($this->orderedBy) ? 'j F Y' : 'j F Y, H:i'));
    }

    public function file(string $key): ?PresentedFile
    {
        return $this->files($key)[0] ?? null;
    }

    /**
     * @return list<PresentedFile> The files the field names that still exist, in order.
     */
    public function files(string $key): array
    {
        $value = $this->raw($key);
        $found = [];

        foreach (is_array($value) ? $value : [$value] as $uuid) {
            if (is_string($uuid) && isset($this->files[strtolower($uuid)])) {
                $found[] = $this->files[strtolower($uuid)];
            }
        }

        return $found;
    }

    public function link(string $key): ?PresentedLink
    {
        return $this->links($key)[0] ?? null;
    }

    /**
     * The entries a relation field links to that a visitor may see, in the
     * order they were picked.
     *
     * @return list<PresentedLink>
     */
    public function links(string $key): array
    {
        return $this->links[$key] ?? [];
    }

    /**
     * The fields a page can show in a generic way, in the model's order. The
     * title and the address are left out because the page shows them already,
     * and so are hidden fields, which are not meant for visitors. A theme
     * that wants one of those can still ask for it by key.
     *
     * "part" is "description" or "picture" for the field the address chose for
     * it, which reads well without its label, and null for every other field.
     *
     * @return list<array{key: string, label: string, type: string, value: mixed, part: 'description'|'picture'|null}>
     */
    public function fields(): array
    {
        $list = [];

        foreach ($this->fields as $key => $field) {
            if ($field['type'] !== 'hidden' && ! in_array($key, $this->leave, true)) {
                $list[] = ['key' => $key, 'label' => $field['label'], 'type' => $field['type'], 'value' => $field['value'], 'part' => match (true) {
                    $key === $this->describedBy => 'description',
                    $key === $this->picturedBy => 'picture',
                    default => null,
                }];
            }
        }

        return $list;
    }

    /**
     * The blocks field the page starts with, when its first block is a hero
     * with a title.
     */
    private function leadingKey(): ?string
    {
        foreach ($this->fields() as $field) {
            if (! $this->has($field['key'])) {
                continue;
            }

            $first = $field['type'] === 'blocks' ? $this->blocks($field['key'])[0] : null;

            return $first?->type === 'hero' && $first->has('title') ? $field['key'] : null;
        }

        return null;
    }

    /**
     * The first text in the blocks that says something about the page, taken
     * from a long text when there is one, since a heading or a caption says
     * little. A hero's large title says what the page is called, and the words
     * on a button say what the button does. A block of entries from a list is
     * about other pages.
     */
    private function firstWords(string $key): string
    {
        $blocks = array_filter($this->blocks($key), fn (PresentedBlock $block) => $block->type !== NewestBlock::KEY);

        foreach ($blocks as $block) {
            $types = array_column($block->fields(), 'type', 'key');

            foreach ($block->words() as $value => $words) {
                if (in_array($types[$value], ['textarea', 'rich_text'], true)) {
                    return $words;
                }
            }
        }

        foreach ($blocks as $block) {
            foreach ($block->words() as $value => $words) {
                if (($block->type !== 'hero' || $value !== 'title') && ! $block->holdsLinkWords($value)) {
                    return $words;
                }
            }
        }

        return '';
    }

    private function plain(string $key): string
    {
        if (($this->fields[$key]['type'] ?? '') !== 'rich_text') {
            return PlainText::oneLine($this->text($key));
        }

        return PlainText::fromHtml($this->cleanStart($this->raw($key)));
    }

    private function cleanStart(mixed $value): string
    {
        return is_string($value) ? $this->cleaner->clean(mb_substr($value, 0, self::READ_AT_START)) : '';
    }

    private function write(CarbonImmutable $date, string $format): string
    {
        try {
            return $date->settings(['locale' => $this->locale])->translatedFormat($format);
        } catch (Throwable) {
            return $date->format($format);
        }
    }
}
