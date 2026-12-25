<?php

namespace App\Import\WordPress;

use App\Models\WordPressImport;
use App\Models\WordPressImportRow;
use DOMElement;
use Illuminate\Support\Facades\DB;

/**
 * Reads an export into ss_wp_import_rows and counts what is in it, for as
 * long as one request allows. The position reached is saved with the rows,
 * so the next request goes on from there.
 */
final class Scanner
{
    /** Post types WordPress keeps for its own workings. */
    private const INTERNAL = [
        'nav_menu_item', 'revision', 'custom_css', 'customize_changeset', 'oembed_cache', 'user_request',
        'wp_block', 'wp_global_styles', 'wp_navigation', 'wp_template', 'wp_template_part', 'wp_font_family', 'wp_font_face',
    ];

    private const BATCH = 25;

    public function __construct(private readonly WxrReader $reader) {}

    /**
     * @param  float  $until  The microtime to stop at.
     *
     * @throws WxrException
     */
    public function scan(WordPressImport $import, float $until): void
    {
        $summary = $import->summary ?? [
            'site' => '',
            'types' => [],
            'categories' => [],
            'tags' => [],
            'authors' => [],
            'media' => 0,
            'hosts' => [],
        ];
        $rows = [];
        $position = $import->scanned;
        $finished = true;

        foreach ($this->reader->elements((string) $import->path, $import->scanned) as $position => $element) {
            $row = $this->read($element, $summary);

            if ($row !== null) {
                $rows[] = ['import_id' => $import->id, 'position' => $position, ...$row];
            }

            if (count($rows) >= self::BATCH) {
                $this->save($import, $rows, $position, $summary);
                $rows = [];
            }

            if (microtime(true) >= $until) {
                $finished = false;

                break;
            }
        }

        $this->save($import, $rows, $position, $summary);

        if ($finished) {
            $import->status = WordPressImport::READY;
            $import->save();
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>  $summary
     */
    private function save(WordPressImport $import, array $rows, int $position, array $summary): void
    {
        DB::transaction(function () use ($import, $rows, $position, $summary) {
            foreach ($rows as $row) {
                DB::table('ss_wp_import_rows')->insertOrIgnore($row);
            }

            $import->scanned = $position;
            $import->summary = $summary;
            $import->source = self::source((string) $summary['site']);
            $import->updated_at = now();
            $import->save();
        });
    }

    /**
     * The address of the exported site without its scheme, which is what
     * tells two WordPress sites apart.
     */
    public static function source(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = rtrim((string) parse_url($url, PHP_URL_PATH), '/');

        return mb_substr($host.$path, 0, 191);
    }

    /**
     * Adds what one element says to the summary, and returns the row to keep
     * for it, if it is a post or a file.
     *
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>|null
     */
    private function read(DOMElement $element, array &$summary): ?array
    {
        switch ($element->nodeName) {
            case 'wp:base_blog_url':
                $summary['site'] = trim($element->textContent);
                break;
            case 'wp:base_site_url':
            case 'link':
                if ($summary['site'] === '') {
                    $summary['site'] = trim($element->textContent);
                }
                break;
            case 'wp:author':
                $author = $this->children($element);
                $login = $author['wp:author_login'] ?? '';
                if ($login !== '') {
                    $summary['authors'][$login] = ($author['wp:author_display_name'] ?? '') ?: $login;
                }
                break;
            case 'wp:category':
                $term = $this->children($element);
                $summary['categories'][$term['wp:category_nicename'] ?? ''] = $term['wp:cat_name'] ?? '';
                break;
            case 'wp:tag':
                $term = $this->children($element);
                $summary['tags'][$term['wp:tag_slug'] ?? ''] = $term['wp:tag_name'] ?? '';
                break;
            case 'item':
                return $this->item($element, $summary);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return array<string, mixed>|null
     */
    private function item(DOMElement $item, array &$summary): ?array
    {
        $values = $this->children($item);
        $type = mb_substr($values['wp:post_type'] ?? 'post', 0, 64);
        $status = $values['wp:status'] ?? 'publish';
        $wpId = (int) ($values['wp:post_id'] ?? 0);

        if ($wpId < 1 || in_array($type, self::INTERNAL, true) || in_array($status, ['trash', 'auto-draft'], true)) {
            return null;
        }

        $meta = [];
        $terms = ['category' => [], 'post_tag' => []];

        foreach ($item->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            if ($child->nodeName === 'category' && isset($terms[$child->getAttribute('domain')])) {
                $domain = $child->getAttribute('domain');
                $name = trim($child->textContent);
                $terms[$domain][] = $name;
                $summary[$domain === 'category' ? 'categories' : 'tags'][$child->getAttribute('nicename')] = $name;
            } elseif ($child->nodeName === 'wp:postmeta') {
                $pair = $this->children($child);
                $meta[$pair['wp:meta_key'] ?? ''] = $pair['wp:meta_value'] ?? '';
            }
        }

        if ($type === 'attachment') {
            $url = trim($values['wp:attachment_url'] ?? '');
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));

            if ($url === '') {
                return null;
            }

            $summary['media']++;

            if ($host !== '' && ! in_array($host, $summary['hosts'], true) && count($summary['hosts']) < 50) {
                $summary['hosts'][] = $host;
            }

            return $this->row(WordPressImportRow::MEDIA, $type, $wpId, [
                'url' => $url,
                'title' => $values['title'] ?? '',
                'alt' => $meta['_wp_attachment_image_alt'] ?? '',
            ]);
        }

        $summary['types'][$type] = ($summary['types'][$type] ?? 0) + 1;
        $login = $values['dc:creator'] ?? '';

        return $this->row(WordPressImportRow::POST, $type, $wpId, [
            'title' => $values['title'] ?? '',
            'slug' => $values['wp:post_name'] ?? '',
            'link' => trim($values['link'] ?? ''),
            'content' => $values['content:encoded'] ?? '',
            'excerpt' => $values['excerpt:encoded'] ?? '',
            'date' => $this->date($values['wp:post_date_gmt'] ?? '', $values['wp:post_date'] ?? ''),
            'status' => $status,
            'password' => ($values['wp:post_password'] ?? '') !== '',
            'author' => $summary['authors'][$login] ?? $login,
            'categories' => $terms['category'],
            'tags' => $terms['post_tag'],
            'thumbnail' => (int) ($meta['_thumbnail_id'] ?? 0),
            'elementor' => isset($meta['_elementor_data']),
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function row(string $kind, string $type, int $wpId, array $payload): array
    {
        return [
            'kind' => $kind,
            'post_type' => $type,
            'wp_id' => $wpId,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            'state' => WordPressImportRow::WAITING,
        ];
    }

    private function date(string $gmt, string $local): ?string
    {
        foreach ([$gmt, $local] as $value) {
            if (preg_match('/^[1-9]\d{3}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', trim($value))) {
                return trim($value);
            }
        }

        return null;
    }

    /**
     * The text of each direct child element, by its name with prefix.
     *
     * @return array<string, string>
     */
    private function children(DOMElement $element): array
    {
        $values = [];

        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $values[$child->nodeName] = $child->textContent;
            }
        }

        return $values;
    }
}
