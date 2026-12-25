<?php

namespace App\AiApps\Tools;

use App\AiApps\SiteAddress;
use App\Api\ApiCaller;
use App\Api\Content\CallerView;
use App\Api\Content\ContentReader;
use App\Api\Refusal;
use App\Entries\EntryCopy;
use App\Entries\PageCheckFailed;
use App\Entries\PageChecks;
use App\Models\SchemaModel;

/**
 * The tool that says what a visitor would trip over on the pages of a model.
 * It changes nothing. It asks the content API for the entries, so a key
 * checks only what it may read.
 */
final class CheckingTool
{
    /** How many entries are checked between two looks at the clock. */
    private const BATCH = 5;

    private const MOST_ENTRIES = 25;

    /** How long one call goes on for, since a link can cost a query. */
    private const MOST_MILLISECONDS = 4000;

    /** Past this many characters of findings, another batch might not fit in one answer. */
    private const ROOM = 18000;

    /** The longest title given, in characters. */
    private const TITLE = 80;

    public function __construct(
        private readonly ApiCaller $caller,
        private readonly SiteAddress $address,
        private readonly ContentReader $reader,
        private readonly PageChecks $checks,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function checkPages(string $model, ?int $id = null, ?string $cursor = null): array
    {
        $described = CallerView::of($this->caller)->model($model);
        $titleKey = EntryCopy::title($described)?->key;
        // Only the title is given back, so nothing else needs reading.
        $fields = $titleKey === null ? null : [$titleKey];
        $until = now()->addMilliseconds(self::MOST_MILLISECONDS);
        $checked = 0;
        // Counted, so that "nothing found" isn't read as "every page is fine".
        $without = 0;
        $found = [];

        do {
            if ($id === null) {
                $page = $this->reader->entries($this->caller, $model, array_filter(
                    ['limit' => min(self::BATCH, self::MOST_ENTRIES - $checked), 'cursor' => $cursor, 'fields' => $fields],
                    fn ($value) => $value !== null,
                ));
                [$entries, $cursor] = [$page['data'], $page['next_cursor']];
            } else {
                [$entries, $cursor] = [[$this->reader->entry($this->caller, $model, $id, $fields)['data']], null];
            }

            foreach ($entries as $entry) {
                $checked++;
                $problems = $this->problems($described, $entry['id']);

                if ($problems === null) {
                    $without++;
                } elseif ($problems !== []) {
                    $found[] = [
                        'id' => $entry['id'],
                        'title' => self::title($entry, $titleKey),
                        'review_url' => $this->address->review($described->id, $entry['id']),
                        'problems' => $problems,
                    ];
                }
            }
        } while ($cursor !== null && $checked < self::MOST_ENTRIES && now()->lessThan($until)
            && mb_strlen((string) json_encode($found, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)) <= self::ROOM);

        return ['checked' => $checked, 'without_page' => $without, 'next_cursor' => $cursor, 'site_content' => $found];
    }

    /**
     * @return list<string>|null
     */
    private function problems(SchemaModel $model, int $entryId): ?array
    {
        try {
            return $this->checks->problems($model, $entryId);
        } catch (PageCheckFailed) {
            throw new Refusal('server_error', 500, 'The check failed on this site. Nothing was changed.');
        }
    }

    /**
     * @param  array<string, mixed>  $entry  As the content API writes it.
     */
    private static function title(array $entry, ?string $key): string
    {
        $value = $key === null ? null : (((array) ($entry['fields'] ?? []))[$key] ?? null);

        return is_string($value) && trim($value) !== ''
            ? mb_substr(trim($value), 0, self::TITLE)
            : "Entry {$entry['id']}";
    }
}
